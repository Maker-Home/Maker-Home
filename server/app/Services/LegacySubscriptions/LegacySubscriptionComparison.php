<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\Capabilities\PaymentPageRequest;
use App\Contracts\Capabilities\PaymentPeriodRequest;
use App\Contracts\Capabilities\PaymentSubscriptionPayment;
use App\Contracts\PermissionAnswer;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\PaymentAbility;
use App\Enums\LegacySubscriptions\LegacySubscriptionComparisonMeasure;
use App\Enums\LegacySubscriptions\LegacySubscriptionDifferenceType;
use App\Enums\LegacySubscriptions\LegacySubscriptionStatus;
use App\Http\Resources\LegacySubscriptions\LegacySubscription as LegacySubscriptionAnswer;
use App\Http\Resources\LegacySubscriptions\LegacySubscriptionComparison as ComparisonAnswer;
use App\Http\Resources\LegacySubscriptions\LegacySubscriptionComparisonItem;
use App\Http\Resources\LegacySubscriptions\LegacySubscriptionComparisonLine;
use App\Http\Resources\LegacySubscriptions\LegacySubscriptionComparisonRefusal;
use App\Http\Resources\LegacySubscriptions\LegacySubscriptionDifference;
use App\Http\Resources\Memberships\Money as MoneyAnswer;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Services\Integrations\GuardedPaymentPlugin;
use App\Services\Integrations\PluginRegistry;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\Caller;
use App\Support\Integrations\IntegrationSettings;
use App\Support\LegacySubscriptions\LegacySubscriptionSettings;
use App\Support\Memberships\MembershipFacts;
use App\Support\Memberships\Money;
use App\Support\PublicId;
use App\Support\Refusal;

/**
 * The legacy subscriptions on record set beside the ones the payment companies run themselves
 * (docs/design.md MIG-35, section 8.8, P6): for each payment plugin in use that reads its company's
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
 * A record here is as {@see LegacySubscriptionAnswers} gives it, and active while it has not ended.
 *
 * The lines count both sides and name nobody. A difference about a person is given only to a caller who
 * may see that person's name and money ({@see LegacySubscriptionListing::shows()}); one about a
 * subscription no record here has holds a payer's address and the company's id, as a payment that matched
 * no member does, so it is given only to a caller who holds `money.heldPayment.view` for every record and
 * sees the name and money of everyone, as a record of nobody yet is answered. Each one left out is counted.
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
     * @param  LegacySubscriptionAnswers  $answers  Each subscription on record, as the API gives it.
     * @param  LegacySubscriptionListing  $listing  Whose subscriptions the caller is given.
     * @param  PermissionAnswer  $permissions  Whether the caller may see the payments that matched no member.
     * @param  MembershipDays  $days  Now, today, and the day of a moment.
     * @param  SettingsReader  $settings  How many days late a payment is late, and the limit on one call to a plugin.
     */
    public function __construct(
        private PluginRegistry $registry,
        private LegacySubscriptionAnswers $answers,
        private LegacySubscriptionListing $listing,
        private PermissionAnswer $permissions,
        private MembershipDays $days,
        private SettingsReader $settings,
    ) {}

    /**
     * The comparison, for each payment plugin in use that reads its company's subscription payments, in the
     * registry's order.
     *
     * @param  Caller  $caller  Who asks.
     */
    public function compare(Caller $caller): ComparisonAnswer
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

        return new ComparisonAnswer($items);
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
                $page = $handed->readSubscriptionPayments(new PaymentPeriodRequest($start, $end, new PaymentPageRequest($cursor, PaymentPageRequest::MAXIMUM_LIMIT)));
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
        $company = $this->atCompany($payments);
        /** @var list<LegacySubscriptionAnswer> $records */
        $records = array_values(array_map(
            fn (LegacySubscription $subscription): LegacySubscriptionAnswer => $this->answers->of($subscription),
            LegacySubscription::query()->where('plugin_id', $pluginKey)->orderBy('id')->get()->all(),
        ));
        $byKey = [];
        foreach ($records as $record) {
            if ($record->companyReference !== null && (! isset($byKey[$record->companyReference]) || $record->status === LegacySubscriptionStatus::Active)) {
                $byKey[$record->companyReference] = $record;
            }
        }
        $live = [];
        foreach ($company as $key => $subscription) {
            if ($this->isLive($subscription, $byKey[$key]->intervalMonths ?? null)) {
                $live[$key] = $subscription;
            }
        }
        $active = array_values(array_filter($records, static fn (LegacySubscriptionAnswer $record): bool => $record->status === LegacySubscriptionStatus::Active));

        $differences = [];
        foreach ($records as $record) {
            $key = $record->companyReference;
            $there = $key === null ? null : ($company[$key] ?? null);
            if ($record->status === LegacySubscriptionStatus::Ended) {
                if ($key !== null && isset($live[$key]) && $there !== null && $record->endedAt !== null && $there['last']->at > $record->endedAt) {
                    $differences[] = $this->difference(LegacySubscriptionDifferenceType::LiveAfterEnded, $record, $key, $there);
                }

                continue;
            }
            if ($key === null) {
                $differences[] = $this->difference(LegacySubscriptionDifferenceType::NoCompanyId, $record, null, null);

                continue;
            }
            if (! isset($live[$key])) {
                $differences[] = $this->difference(LegacySubscriptionDifferenceType::NotLiveAtCompany, $record, $key, $there);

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
        $order = array_flip(array_map(static fn (LegacySubscriptionDifferenceType $type): string => $type->value, LegacySubscriptionDifferenceType::cases()));
        usort($differences, static fn (array $one, array $other): int => [$order[$one['row']->type->value], $one['name'], $one['row']->companyReference ?? '']
            <=> [$order[$other['row']->type->value], $other['name'], $other['row']->companyReference ?? '']);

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

        return new LegacySubscriptionComparisonItem($pluginId, $from, $until, null, $this->lines($live, $active), $given, $notShown);
    }

    /**
     * What the company's payments say of each subscription it runs.
     *
     * @param  array<string, PaymentSubscriptionPayment>  $payments  The payments read.
     * @return array<string, array{last: PaymentSubscriptionPayment, lastDay: string, payer: ?string, count: int, interval: ?int}>
     */
    private function atCompany(array $payments): array
    {
        $grouped = [];
        foreach ($payments as $payment) {
            $grouped[$payment->subscriptionKey][] = $payment;
        }
        $company = [];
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
            $company[(string) $key] = ['last' => $last, 'lastDay' => $lastDay, 'payer' => $payer, 'count' => count($taken), 'interval' => $interval];
        }

        return $company;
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
        $lastDay = MembershipFacts::addDays(LegacySubscriptionsNotPaid::addMonths($subscription['lastDay'], $months), $this->settings->integer(LegacySubscriptionSettings::LATE_DAYS));

        return $this->days->today() <= $lastDay;
    }

    /**
     * A difference, with the name it is ordered by and the record it is about.
     *
     * @param  LegacySubscriptionDifferenceType  $type  How they differ.
     * @param  ?LegacySubscriptionAnswer  $record  The subscription on record; null where none has the company's id.
     * @param  ?string  $key  The company's id for it; null where the record has none.
     * @param  ?array{last: PaymentSubscriptionPayment, lastDay: string, payer: ?string, count: int, interval: ?int}  $there  What the company's payments say of it; null where none was read.
     * @return array{row: LegacySubscriptionDifference, name: string, record: ?LegacySubscriptionAnswer}
     */
    private function difference(LegacySubscriptionDifferenceType $type, ?LegacySubscriptionAnswer $record, ?string $key, ?array $there): array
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
                $there === null ? null : MoneyAnswer::of($there['last']->amount),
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
     * ordered by currency and then amount, and by interval ordered by months.
     *
     * @param  array<string, array{last: PaymentSubscriptionPayment, lastDay: string, payer: ?string, count: int, interval: ?int}>  $live  The live subscriptions at the company.
     * @param  list<LegacySubscriptionAnswer>  $active  The active subscriptions on record.
     * @return list<LegacySubscriptionComparisonLine>
     */
    private function lines(array $live, array $active): array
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
            new LegacySubscriptionComparisonLine(LegacySubscriptionComparisonMeasure::NoCompanyId, null, null, 0, count(array_filter($active, static fn (LegacySubscriptionAnswer $record): bool => $record->companyReference === null))),
        ];
        ksort($amounts, SORT_STRING);
        foreach ($amounts as $currency => $ofCurrency) {
            ksort($ofCurrency, SORT_NUMERIC);
            foreach ($ofCurrency as $amount => $counts) {
                $lines[] = new LegacySubscriptionComparisonLine(LegacySubscriptionComparisonMeasure::ByAmount, MoneyAnswer::of(new Money((int) $amount, (string) $currency)), null, $counts['company'] ?? 0, $counts['here'] ?? 0);
            }
        }
        ksort($intervals, SORT_NUMERIC);
        foreach ($intervals as $months => $counts) {
            $lines[] = new LegacySubscriptionComparisonLine(LegacySubscriptionComparisonMeasure::ByInterval, null, (int) $months, $counts['company'] ?? 0, $counts['here'] ?? 0);
        }

        return $lines;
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
        foreach ([Permission::MoneyHeldPaymentView, Permission::MembersPersonView, VisibilityClass::Money->seenWith()] as $permission) {
            if ($this->permissions->holdsForEveryRecord($caller, $permission) !== true) {
                return false;
            }
        }

        return true;
    }
}
