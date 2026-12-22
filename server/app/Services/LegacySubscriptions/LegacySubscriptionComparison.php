<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\Authorizer;
use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentSubscriptionPayment;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\LegacySubscriptions\LegacyShadowRowType;
use App\Enums\LegacySubscriptions\LegacySubscriptionComparisonMeasure;
use App\Enums\LegacySubscriptions\LegacySubscriptionDifferenceType;
use App\Enums\LegacySubscriptions\LegacySubscriptionStatus;
use App\Http\Resources\LegacySubscriptions\LegacySubscription as LegacySubscriptionResource;
use App\Http\Resources\LegacySubscriptions\LegacySubscriptionComparison as ComparisonResource;
use App\Http\Resources\LegacySubscriptions\LegacySubscriptionComparisonItem;
use App\Http\Resources\LegacySubscriptions\LegacySubscriptionComparisonLine;
use App\Http\Resources\LegacySubscriptions\LegacySubscriptionComparisonRefusal;
use App\Http\Resources\LegacySubscriptions\LegacySubscriptionDifference;
use App\Http\Resources\Memberships\Money as MoneyResource;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\LegacySubscriptions\LegacySubscriptionReport;
use App\Models\Memberships\Membership;
use App\Services\Integrations\GuardedPaymentPlugin;
use App\Services\Integrations\PluginRegistry;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\Caller;
use App\Support\Integrations\IntegrationSettings;
use App\Support\LegacySubscriptions\LegacySubscriptionSettings;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\Money;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * The legacy subscriptions on record set beside the ones the payment companies run themselves
 * (MIG-35, docs/design.md section 8.8, P6): for each payment plugin in use that reads its company's
 * subscription payments, the payments it took over the last {@see PERIODS} periods of {@see PERIOD_DAYS}
 * days, read the oldest first a page at a time, grouped by the subscription's id at the company, and set
 * beside that plugin's subscriptions on record. It only reads: it writes nothing, messages nobody, and
 * changes no membership, invoice, standing or access.
 *
 * A subscription at the company is what its payments say of it: its last payment's amount, day and payer,
 * how many were read, and its interval, the most common gap between two of its payments in months, rounded and
 * at least one (none with one payment), so one paused and taken up again keeps its own. It is live while today is no later than its last payment's day plus
 * its interval (the company's, or else the record's here, or else {@see MONTHS_UNKNOWN}) plus the days a
 * payment may be late ({@see LegacySubscriptionSettings::LATE_DAYS}), the rule a late payment is judged by.
 * A record here is as {@see LegacySubscriptionResources} gives it, and active while it has not ended.
 *
 * The lines count both sides and name nobody. A difference about a person is given only to a caller who
 * may see that person's name and money ({@see LegacySubscriptionListing::shows()}); one about a
 * subscription no record here has holds a payer's address and the company's id, as a payment that matched
 * no member does, so it is given only to a caller who holds `money.heldPayment.view` for every record and
 * sees the name and money of everyone, as a record of nobody yet is answered. Each one left out is counted.
 *
 * Of each subscription whose membership the import source still bills, the company's payments are set
 * beside the payments the listener would have recorded, its shadow rows (MIG-37, {@see shadowCheck()}):
 * three lines count them, and each payment or row left alone, and each pair of another amount, is a
 * difference under the same rule.
 *
 * A plugin whose read is refused, which fails, or which answers late, or whose whole reading runs past the
 * limit on one call to a plugin, is answered with its refusal and nothing else, and the other plugins as ever. Nothing of a payment or a payer is logged.
 */
final readonly class LegacySubscriptionComparison
{
    /** How many periods are read, back from now. */
    public const int PERIODS = 13;

    /** How many days one period spans. */
    public const int PERIOD_DAYS = 30;

    /** The most pages read of one period, past which the plugin's read is refused. */
    public const int MOST_PAGES = 100;

    /** The interval in months of a subscription whose interval neither the company's payments nor the record give. */
    public const int MONTHS_UNKNOWN = 12;

    /** The days in a month, on average, by which the days between two payments are read as months. */
    private const float DAYS_IN_A_MONTH = 30.4375;

    /**
     * @param  PluginRegistry  $registry  The payment plugins.
     * @param  LegacySubscriptionResources  $resources  Each subscription on record, as the API gives it.
     * @param  LegacySubscriptionListing  $listing  Whose subscriptions the caller is given.
     * @param  Authorizer  $permissions  Whether the caller may see the payments that matched no member.
     * @param  MembershipDays  $days  Now, today, and the day of a moment.
     * @param  SettingsReader  $settings  How many days late a payment is late, and the limit on one call to a plugin.
     * @param  LegacyShadowRows  $shadowRows  What the listener would have recorded of each subscription.
     */
    public function __construct(
        private PluginRegistry $registry,
        private LegacySubscriptionResources $resources,
        private LegacySubscriptionListing $listing,
        private Authorizer $permissions,
        private MembershipDays $days,
        private SettingsReader $settings,
        private LegacyShadowRows $shadowRows,
    ) {}

    /**
     * The comparison, for each payment plugin in use that reads its company's subscription payments, in the
     * registry's order.
     *
     * @param  Caller  $caller  Who asks.
     */
    public function compare(Caller $caller): ComparisonResource
    {
        $until = $this->days->now();
        $from = $until->modify('-'.(self::PERIODS * self::PERIOD_DAYS).' days');
        $items = [];
        foreach ($this->registry->ofCapability(Capability::PaymentInterface) as $plugin) {
            if ($plugin->recordId === null || ! $plugin->can(PaymentAbility::ReadsSubscriptionPayments)) {
                continue;
            }
            $handed = $this->registry->paymentPlugin($plugin);
            $read = $handed instanceof GuardedPaymentPlugin ? $this->read($handed, $from, $until) : $handed;
            $items[] = $read instanceof Refusal
                ? new LegacySubscriptionComparisonItem($plugin->id, $from, $until, new LegacySubscriptionComparisonRefusal($read->code, $read->message), [], [], 0)
                : $this->item($plugin->id, $plugin->recordId, $from, $until, $read, $caller);
        }

        return new ComparisonResource($items);
    }

    /**
     * Every subscription payment a plugin's company took over the time read, each once by the company's id
     * for it, the periods read the oldest first and each a page at a time. The whole reading of one plugin
     * is held to the limit on one call to a plugin, so a company that answers each page slowly, but each
     * within the limit, does not hold the request until the web server cuts it off.
     *
     * @param  GuardedPaymentPlugin  $handed  The plugin, as the registry hands it.
     * @param  \DateTimeImmutable  $from  The first moment read.
     * @param  \DateTimeImmutable  $until  The moment after the last.
     * @return array<string, PaymentSubscriptionPayment>|Refusal The payments, by the company's id for each;
     *                                                           the refusal of a page, or one with code
     *                                                           `unavailable` for a period that did not end in
     *                                                           {@see MOST_PAGES} pages, or for a reading that
     *                                                           has run past the limit on one call to a plugin,
     *                                                           `pluginCallSeconds`, before its next page.
     */
    private function read(GuardedPaymentPlugin $handed, \DateTimeImmutable $from, \DateTimeImmutable $until): array|Refusal
    {
        $payments = [];
        $started = $this->days->now();
        $limit = max(1, $this->settings->integer(IntegrationSettings::CALL_SECONDS));
        for ($period = 0; $period < self::PERIODS; $period++) {
            $start = $from->modify('+'.($period * self::PERIOD_DAYS).' days');
            $end = $period === self::PERIODS - 1 ? $until : $from->modify('+'.(($period + 1) * self::PERIOD_DAYS).' days');
            $cursor = null;
            for ($pages = 0; ; $pages++) {
                if ($pages === self::MOST_PAGES) {
                    return new Refusal(RefusalCode::Unavailable, 'The payment company answered more than one comparison reads. Compare by hand.', 'A period ran past '.self::MOST_PAGES.' pages.');
                }
                $took = $this->days->now()->getTimestamp() - $started->getTimestamp();
                if ($took > $limit) {
                    return new Refusal(RefusalCode::Unavailable, 'The payment company took too long to answer. Try again later.', "The reading ran {$took} seconds, past the limit of {$limit} on one call to a plugin.");
                }
                $page = $handed->listSubscriptionPayments(new PaymentPeriodRequest($start, $end, new PaymentPageRequest($cursor, PaymentPageRequest::MAXIMUM_LIMIT)));
                if ($page instanceof Refusal) {
                    return $page;
                }
                foreach ($page->payments as $payment) {
                    $payments[$payment->paymentReference] ??= $payment;
                }
                if ($page->nextCursor === null) {
                    break;
                }
                $cursor = $page->nextCursor;
            }
        }

        return $payments;
    }

    /**
     * One plugin's item: its lines and the differences the caller is given.
     *
     * @param  PublicId  $pluginId  The plugin's id.
     * @param  int  $pluginKey  Its row key.
     * @param  \DateTimeImmutable  $from  The first moment read.
     * @param  \DateTimeImmutable  $until  The moment after the last.
     * @param  array<string, PaymentSubscriptionPayment>  $payments  The payments read.
     * @param  Caller  $caller  Who asks.
     */
    private function item(PublicId $pluginId, int $pluginKey, \DateTimeImmutable $from, \DateTimeImmutable $until, array $payments, Caller $caller): LegacySubscriptionComparisonItem
    {
        $provider = $this->getAtProvider($payments);
        $models = array_values(LegacySubscription::query()->where('plugin_id', $pluginKey)->orderBy('id')->get()->all());
        /** @var list<LegacySubscriptionResource> $records */
        $records = array_map(
            fn (LegacySubscription $subscription): LegacySubscriptionResource => $this->resources->of($subscription),
            $models,
        );
        $byKey = [];
        foreach ($records as $record) {
            if ($record->providerReference !== null && (! isset($byKey[$record->providerReference]) || $record->status === LegacySubscriptionStatus::Active)) {
                $byKey[$record->providerReference] = $record;
            }
        }
        $live = [];
        foreach ($provider as $key => $subscription) {
            if ($this->isLive($subscription, $byKey[$key]->intervalMonths ?? null)) {
                $live[$key] = $subscription;
            }
        }
        $active = array_values(array_filter($records, static fn (LegacySubscriptionResource $record): bool => $record->status === LegacySubscriptionStatus::Active));

        $differences = [];
        foreach ($records as $record) {
            $key = $record->providerReference;
            $there = $key === null ? null : ($provider[$key] ?? null);
            if ($record->status === LegacySubscriptionStatus::Ended) {
                if ($key !== null && isset($live[$key]) && $there !== null && $record->endedAt !== null && $there['last']->at > $record->endedAt) {
                    $differences[] = $this->difference(LegacySubscriptionDifferenceType::LiveAfterEnded, $record, $key, $there);
                }

                continue;
            }
            if ($key === null) {
                $differences[] = $this->difference(LegacySubscriptionDifferenceType::NoProviderId, $record, null, null);

                continue;
            }
            if (! isset($live[$key])) {
                $differences[] = $this->difference(LegacySubscriptionDifferenceType::NotActiveAtProvider, $record, $key, $there);

                continue;
            }
            $amount = $live[$key]['last']->amount;
            if ($record->amount !== null && ($record->amount->amount !== $amount->amount || $record->amount->currency !== $amount->currency)) {
                $differences[] = $this->difference(LegacySubscriptionDifferenceType::AmountDiffers, $record, $key, $live[$key]);
            }
            if ($record->intervalMonths !== null && $live[$key]['interval'] !== null && $record->intervalMonths !== $live[$key]['interval']) {
                $differences[] = $this->difference(LegacySubscriptionDifferenceType::IntervalDiffers, $record, $key, $live[$key]);
            }
        }
        foreach ($live as $key => $subscription) {
            if (! isset($byKey[$key])) {
                $differences[] = $this->difference(LegacySubscriptionDifferenceType::NoRecordHere, null, (string) $key, $subscription);
            }
        }
        [$shadowDifferences, $shadowCounts] = $this->shadowCheck($models, $records, $payments);
        $differences = [...$differences, ...$shadowDifferences];
        $order = array_flip(array_map(static fn (LegacySubscriptionDifferenceType $type): string => $type->value, LegacySubscriptionDifferenceType::cases()));
        usort($differences, static fn (array $one, array $other): int => [$order[$one['row']->type->value], $one['name'], $one['row']->providerReference ?? '']
            <=> [$order[$other['row']->type->value], $other['name'], $other['row']->providerReference ?? '']);

        $given = [];
        $notShown = 0;
        $sees = [];
        $seesNobodysYet = null;
        foreach ($differences as ['row' => $row, 'record' => $record]) {
            $shown = $record === null
                ? ($seesNobodysYet ??= $this->seesNobodysYet($caller))
                : ($sees[$record->person->id->value] ??= $this->listing->shows($caller, $record));
            if ($shown) {
                $given[] = $row;
            } else {
                $notShown++;
            }
        }

        return new LegacySubscriptionComparisonItem($pluginId, $from, $until, null, $this->lines($live, $active, $shadowCounts), $given, $notShown);
    }

    /**
     * What the company's payments say of each subscription it runs.
     *
     * @param  array<string, PaymentSubscriptionPayment>  $payments  The payments read.
     * @return array<string, array{last: PaymentSubscriptionPayment, lastDay: string, payer: ?string, count: int, interval: ?int}>
     */
    private function getAtProvider(array $payments): array
    {
        $grouped = [];
        foreach ($payments as $payment) {
            $grouped[$payment->subscriptionKey][] = $payment;
        }
        $provider = [];
        foreach ($grouped as $key => $taken) {
            usort($taken, static fn (PaymentSubscriptionPayment $one, PaymentSubscriptionPayment $other): int => [$one->at, $one->paymentReference] <=> [$other->at, $other->paymentReference]);
            $last = $taken[count($taken) - 1];
            $lastDay = $this->days->dayOf($last->at);
            $interval = $this->interval($taken);
            $payer = null;
            foreach (array_reverse($taken) as $payment) {
                if ($payment->payerAddress !== null) {
                    $payer = $payment->payerAddress;

                    break;
                }
            }
            $provider[(string) $key] = ['last' => $last, 'lastDay' => $lastDay, 'payer' => $payer, 'count' => count($taken), 'interval' => $interval];
        }

        return $provider;
    }

    /**
     * The interval of a subscription in months: the most common gap between two of its payments one after
     * the other, each in months, rounded and at least one, so a subscription paused and taken up again
     * keeps its own; of gaps as common, the newest. None with one payment.
     *
     * @param  non-empty-list<PaymentSubscriptionPayment>  $taken  Its payments, the oldest first.
     */
    private function interval(array $taken): ?int
    {
        $counts = [];
        $newest = [];
        for ($index = 1; $index < count($taken); $index++) {
            $between = (int) (new \DateTimeImmutable($this->days->dayOf($taken[$index - 1]->at)))->diff(new \DateTimeImmutable($this->days->dayOf($taken[$index]->at)))->days;
            $months = max(1, (int) round($between / self::DAYS_IN_A_MONTH));
            $counts[$months] = ($counts[$months] ?? 0) + 1;
            $newest[$months] = $index;
        }
        $interval = null;
        foreach ($counts as $months => $count) {
            if ($interval === null || [$count, $newest[$months]] > [$counts[$interval], $newest[$interval]]) {
                $interval = $months;
            }
        }

        return $interval;
    }

    /**
     * Whether a subscription is live at the company: today is no later than its last payment's day, plus its
     * interval, plus the days a payment may be late.
     *
     * @param  array{last: PaymentSubscriptionPayment, lastDay: string, payer: ?string, count: int, interval: ?int}  $subscription  What its payments say.
     * @param  ?int  $recordMonths  The interval on record of the subscription here with its id, where one is.
     */
    private function isLive(array $subscription, ?int $recordMonths): bool
    {
        $months = $subscription['interval'] ?? $recordMonths ?? self::MONTHS_UNKNOWN;
        $lastDay = MembershipDetails::addDays(LegacySubscriptionsNotPaid::addMonths($subscription['lastDay'], $months), $this->settings->integer(LegacySubscriptionSettings::LATE_DAYS));

        return $this->days->today() <= $lastDay;
    }

    /**
     * A difference, with the name it is ordered by and the record it is about.
     *
     * @param  LegacySubscriptionDifferenceType  $type  How they differ.
     * @param  ?LegacySubscriptionResource  $record  The subscription on record; null where none has the company's id.
     * @param  ?string  $key  The company's id for it; null where the record has none.
     * @param  ?array{last: PaymentSubscriptionPayment, lastDay: string, payer: ?string, count: int, interval: ?int}  $there  What the company's payments say of it; null where none was read.
     * @return array{row: LegacySubscriptionDifference, name: string, record: ?LegacySubscriptionResource}
     */
    private function difference(LegacySubscriptionDifferenceType $type, ?LegacySubscriptionResource $record, ?string $key, ?array $there): array
    {
        return [
            'row' => new LegacySubscriptionDifference(
                $type,
                $record?->id,
                $record?->person,
                $key,
                $record->payerEmail ?? $there['payer'] ?? null,
                $record?->amount,
                $record?->intervalMonths,
                $record?->lastPaymentOn,
                $there === null ? null : MoneyResource::of($there['last']->amount),
                $there['interval'] ?? null,
                $there['lastDay'] ?? null,
                $there['count'] ?? 0,
            ),
            'name' => $record === null ? '' : $record->person->name,
            'record' => $record,
        ];
    }

    /**
     * The lines, in the order of their measures: every subscription, those with no company id, by amount
     * ordered by currency and then amount, by interval ordered by months, and the shadow check's three.
     *
     * @param  array<string, array{last: PaymentSubscriptionPayment, lastDay: string, payer: ?string, count: int, interval: ?int}>  $live  The live subscriptions at the company.
     * @param  list<LegacySubscriptionResource>  $active  The active subscriptions on record.
     * @param  array{0: int, 1: int, 2: int}  $shadow  Of the shadow check: the company's payments no shadow row answers, the shadow rows no payment answers, and the pairs whose amounts differ.
     * @return list<LegacySubscriptionComparisonLine>
     */
    private function lines(array $live, array $active, array $shadow): array
    {
        $amounts = [];
        $intervals = [];
        foreach ($live as $subscription) {
            $amount = $subscription['last']->amount;
            $amounts[$amount->currency][$amount->amount]['company'] = ($amounts[$amount->currency][$amount->amount]['company'] ?? 0) + 1;
            if ($subscription['interval'] !== null) {
                $intervals[$subscription['interval']]['company'] = ($intervals[$subscription['interval']]['company'] ?? 0) + 1;
            }
        }
        foreach ($active as $record) {
            if ($record->amount !== null) {
                $amounts[$record->amount->currency][$record->amount->amount]['here'] = ($amounts[$record->amount->currency][$record->amount->amount]['here'] ?? 0) + 1;
            }
            if ($record->intervalMonths !== null) {
                $intervals[$record->intervalMonths]['here'] = ($intervals[$record->intervalMonths]['here'] ?? 0) + 1;
            }
        }
        $lines = [
            new LegacySubscriptionComparisonLine(LegacySubscriptionComparisonMeasure::Subscriptions, null, null, count($live), count($active)),
            new LegacySubscriptionComparisonLine(LegacySubscriptionComparisonMeasure::NoProviderId, null, null, 0, count(array_filter($active, static fn (LegacySubscriptionResource $record): bool => $record->providerReference === null))),
        ];
        ksort($amounts, SORT_STRING);
        foreach ($amounts as $currency => $ofCurrency) {
            ksort($ofCurrency, SORT_NUMERIC);
            foreach ($ofCurrency as $amount => $counts) {
                $lines[] = new LegacySubscriptionComparisonLine(LegacySubscriptionComparisonMeasure::ByAmount, MoneyResource::of(new Money((int) $amount, (string) $currency)), null, $counts['company'] ?? 0, $counts['here'] ?? 0);
            }
        }
        ksort($intervals, SORT_NUMERIC);
        foreach ($intervals as $months => $counts) {
            $lines[] = new LegacySubscriptionComparisonLine(LegacySubscriptionComparisonMeasure::ByInterval, null, (int) $months, $counts['company'] ?? 0, $counts['here'] ?? 0);
        }
        $lines[] = new LegacySubscriptionComparisonLine(LegacySubscriptionComparisonMeasure::PaymentsWithoutShadowRow, null, null, $shadow[0], 0);
        $lines[] = new LegacySubscriptionComparisonLine(LegacySubscriptionComparisonMeasure::ShadowRowsWithoutPayment, null, null, 0, $shadow[1]);
        $lines[] = new LegacySubscriptionComparisonLine(LegacySubscriptionComparisonMeasure::ShadowAmountsDiffer, null, null, $shadow[2], $shadow[2]);

        return $lines;
    }

    /**
     * The check of what the listener would have recorded (MIG-37): for each subscription on record, not
     * ended, with the company's id, whose membership the import source still bills, each payment the
     * company took of it on or after the first day of any shadow row of the plugin's subscriptions, the day
     * the listener began to be given the notifications, set beside the shadow rows of a payment recorded
     * from that day. A payment and a row are paired by the company's id for the payment where the row's
     * report names one, and by the day where it names none. The differences of a payment no row answers, of
     * a row no payment answers and of a pair whose amounts differ, and how many of each. Nothing is read
     * where no shadow row was written.
     *
     * @param  list<LegacySubscription>  $models  The plugin's subscriptions on record.
     * @param  list<LegacySubscriptionResource>  $records  The same, as the API gives them, in the same order.
     * @param  array<string, PaymentSubscriptionPayment>  $payments  The payments read.
     * @return array{0: list<array{row: LegacySubscriptionDifference, name: string, record: ?LegacySubscriptionResource}>, 1: array{0: int, 1: int, 2: int}}
     */
    private function shadowCheck(array $models, array $records, array $payments): array
    {
        $rows = [];
        $since = null;
        foreach ($models as $index => $model) {
            if ($model->provider_reference === null || $model->ended_at !== null || Membership::query()->whereKey($model->membership_id)->first()?->isInChargeElsewhere() !== true) {
                continue;
            }
            $ofModel = array_values(array_filter($this->shadowRows->of($model->public_id), static fn (array $row): bool => $row['type'] === LegacyShadowRowType::PaymentRecorded));
            $rows[$index] = $ofModel;
            foreach ($ofModel as $row) {
                $since = $since === null || $row['onDay'] < $since ? $row['onDay'] : $since;
            }
        }
        if ($since === null) {
            return [[], [0, 0, 0]];
        }
        $reportIds = [];
        foreach ($rows as $ofModel) {
            foreach ($ofModel as $row) {
                if ($row['reportId'] !== null) {
                    $reportIds[] = $row['reportId'];
                }
            }
        }
        $paymentOf = $reportIds === [] ? [] : LegacySubscriptionReport::query()->whereIn('public_id', array_values(array_unique($reportIds)))->whereNotNull('payment_reference')->pluck('payment_reference', 'public_id')->all();
        $differences = [];
        $counts = [0, 0, 0];
        foreach ($rows as $index => $ofModel) {
            $record = $records[$index];
            $key = (string) $models[$index]->provider_reference;
            $theirs = array_values(array_filter($payments, fn (PaymentSubscriptionPayment $payment): bool => $payment->subscriptionKey === $key && $this->days->dayOf($payment->at) >= $since));
            usort($theirs, static fn (PaymentSubscriptionPayment $one, PaymentSubscriptionPayment $other): int => [$one->at, $one->paymentReference] <=> [$other->at, $other->paymentReference]);
            $open = $ofModel;
            foreach ($theirs as $payment) {
                $day = $this->days->dayOf($payment->at);
                $paired = null;
                foreach ($open as $at => $row) {
                    if ($row['reportId'] !== null && ($paymentOf[$row['reportId']] ?? null) === $payment->paymentReference) {
                        $paired = $at;

                        break;
                    }
                }
                if ($paired === null) {
                    foreach ($open as $at => $row) {
                        if (($row['reportId'] === null || ! isset($paymentOf[$row['reportId']])) && $row['onDay'] === $day) {
                            $paired = $at;

                            break;
                        }
                    }
                }
                $there = ['last' => $payment, 'lastDay' => $day, 'payer' => null, 'count' => 1, 'interval' => null];
                if ($paired === null) {
                    $counts[0]++;
                    $differences[] = $this->shadowDifference(LegacySubscriptionDifferenceType::NoShadowRow, $record, $key, null, $there);

                    continue;
                }
                $row = $open[$paired];
                unset($open[$paired]);
                $amount = $row['amount'];
                if ($amount === null || $amount->amount !== $payment->amount->amount || $amount->currency !== $payment->amount->currency) {
                    $counts[2]++;
                    $differences[] = $this->shadowDifference(LegacySubscriptionDifferenceType::ShadowAmountDiffers, $record, $key, $row, $there);
                }
            }
            foreach ($open as $row) {
                $counts[1]++;
                $differences[] = $this->shadowDifference(LegacySubscriptionDifferenceType::ShadowRowWithoutPayment, $record, $key, $row, null);
            }
        }

        return [$differences, $counts];
    }

    /**
     * A difference of the shadow check: the shadow row's amount and day in place of what is on record, and
     * the one payment's in place of what the company's payments say.
     *
     * @param  LegacySubscriptionDifferenceType  $type  How they differ.
     * @param  LegacySubscriptionResource  $record  The subscription on record.
     * @param  string  $key  The company's id for it.
     * @param  ?array{type: LegacyShadowRowType, onDay: string, amount: ?Money, reportId: ?string}  $row  The shadow row; null where none answers the payment.
     * @param  ?array{last: PaymentSubscriptionPayment, lastDay: string, payer: ?string, count: int, interval: ?int}  $there  The payment; null where none answers the row.
     * @return array{row: LegacySubscriptionDifference, name: string, record: ?LegacySubscriptionResource}
     */
    private function shadowDifference(LegacySubscriptionDifferenceType $type, LegacySubscriptionResource $record, string $key, ?array $row, ?array $there): array
    {
        return [
            'row' => new LegacySubscriptionDifference(
                $type,
                $record->id,
                $record->person,
                $key,
                $record->payerEmail,
                $row === null || $row['amount'] === null ? null : MoneyResource::of($row['amount']),
                $record->intervalMonths,
                $row['onDay'] ?? null,
                $there === null ? null : MoneyResource::of($there['last']->amount),
                null,
                $there['lastDay'] ?? null,
                $there === null ? 0 : 1,
            ),
            'name' => $record->person->name,
            'record' => $record,
        ];
    }

    /**
     * Whether the caller is given a difference about a subscription no record here has: it holds a payer's
     * address and the company's id, as a payment that matched no member does, and names nobody yet, so it
     * is given to a caller who may see those payments, every person and the money of everyone.
     *
     * @param  Caller  $caller  Who asks.
     */
    private function seesNobodysYet(Caller $caller): bool
    {
        foreach ([Permission::MoneyHeldPaymentView, Permission::MembersPersonView, VisibilityClass::Money->getVisibilityPermission()] as $permission) {
            if ($this->permissions->checkAllRecords($caller, $permission) !== true) {
                return false;
            }
        }

        return true;
    }
}
