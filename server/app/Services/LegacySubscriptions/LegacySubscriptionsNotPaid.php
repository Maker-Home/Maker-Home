<?php

declare(strict_types=1);

namespace App\Services\LegacySubscriptions;

use App\Contracts\NamedLock;
use App\Contracts\Recovery\OpenRecoveryCaseRequest;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Contracts\SettingsReader;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\LegacySubscriptions\HeldPaymentReason;
use App\Enums\LegacySubscriptions\LegacyShadowRowType;
use App\Enums\LegacySubscriptions\LegacySubscriptionStatus;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Recovery\RecoveryCause;
use App\Models\LegacySubscriptions\LegacySubscription;
use App\Models\LegacySubscriptions\LegacySubscriptionReport;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\Recovery\RecoveryCaseLine;
use App\Services\Billing\MembershipDueItems;
use App\Services\Memberships\MembershipDays;
use App\Services\Memberships\MembershipPlans;
use App\Support\Integrations\InstalledPlugin;
use App\Support\LegacySubscriptions\LegacySubscriptionDetails;
use App\Support\LegacySubscriptions\LegacySubscriptionSettings;
use App\Support\Memberships\MembershipDetails;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Psr\Log\LoggerInterface;

/**
 * A payment of a subscription the payment company runs itself that failed, was skipped, or did not come
 * (PAY-56, PAY-58, INT-16).
 *
 * The system cannot charge such a subscription, so nothing here retries anything. The membership's term is
 * invoiced if it is not, telling nobody, and a case of a failed payment opens for its line under the cause
 * `subscriptionNotPaid`, which runs the subscription's own sequence of messages: fix it at the payment
 * company, or pay here. A thing has one open case, so a second failure of the same term adds nothing. The
 * payment company retries a skipped payment itself, and one that arrives pays the line, so the case is
 * recovered. A failure older than a payment on record, and one of a subscription that ended, change
 * nothing. While the import source bills the membership, a shadow row says that a case would have opened
 * (MIG-37). Silence is news too: a payment is expected one interval after the last, by the interval the
 * company last reported or else by the plan's term, and when it is some days late (a setting) with nothing
 * on record, the same is done, once for each term.
 */
final readonly class LegacySubscriptionsNotPaid
{
    /** How long a subscription's turn of the daily run waits for a report of it, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  ConnectionResolverInterface  $connections  A transaction for each subscription of the daily run. Its default connection is asked at each call.
     * @param  NamedLock  $locks  Each subscription's lock, the one its reports are taken under.
     * @param  LegacySubscriptions  $subscriptions  Finds the subscription, its membership and its history.
     * @param  LegacySubscriptionPayments  $payments  The membership's term line, invoiced if it is not.
     * @param  MembershipDueItems  $dueItems  The membership's payer, and the day it renews next.
     * @param  RecoveryCaseRepository  $cases  Opens the case.
     * @param  LegacyShadowRows  $shadow  What would have been done while the import source bills.
     * @param  MembershipDays  $days  Today, and the payment company's day of a moment.
     * @param  SettingsReader  $settings  How many days late a payment opens a case.
     * @param  LoggerInterface  $log  The log.
     * @param  MembershipPlans  $plans  The plan a membership is on today.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private NamedLock $locks,
        private LegacySubscriptions $subscriptions,
        private LegacySubscriptionPayments $payments,
        private MembershipDueItems $dueItems,
        private RecoveryCaseRepository $cases,
        private LegacyShadowRows $shadow,
        private MembershipDays $days,
        private SettingsReader $settings,
        private LoggerInterface $log,
        private MembershipPlans $plans,
    ) {}

    /**
     * Act on a report of a payment that failed or was skipped, once it is kept. Must be called inside the
     * transaction the report is taken in.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose call reported it, with a record.
     * @param  LegacySubscriptionReport  $kept  The report, as kept.
     * @param  ?string  $payerEmail  The payer's email address the report carries, which links a subscription no record has the id of.
     */
    public function failed(InstalledPlugin $plugin, LegacySubscriptionReport $kept, ?string $payerEmail): void
    {
        if ($plugin->recordId === null) {
            throw new \LogicException('A failure is acted on from a plugin on record.');
        }
        $subscription = $this->subscriptions->byReference($plugin->recordId, $kept->subscription_reference)
            ?? $this->subscriptions->linkByEmail($plugin->recordId, $kept->subscription_reference, $payerEmail);
        if ($subscription instanceof HeldPaymentReason) {
            $this->log->info('A failed payment of a subscription matches no member, and is kept in its history alone', ['reportId' => $kept->public_id, 'reason' => $subscription->value]);

            return;
        }
        if ($this->subscriptions->paidAfter($subscription, $kept->reported_at)) {
            $this->log->info('A failed payment of a subscription is older than a payment on record, and changes nothing', ['legacySubscriptionId' => $subscription->public_id]);

            return;
        }
        $this->open($subscription, $this->days->dayOf($kept->reported_at), $kept->public_id, false);
    }

    /**
     * Open a case for each subscription whose payment is late past the setting's days, once for each term:
     * the daily run (PAY-58). Each subscription is taken in a transaction of its own, under its lock.
     *
     * @return int How many cases were opened or shadow rows written now.
     */
    public function openLate(): int
    {
        $today = $this->days->today();
        $lateDays = $this->settings->integer(LegacySubscriptionSettings::LATE_DAYS);
        $opened = 0;
        $keys = LegacySubscription::query()->whereNull('ended_at')->whereNotNull('provider_reference')->orderBy('id')->pluck('id')->all();
        foreach ($keys as $key) {
            $opened += $this->connections->connection()->transaction(function () use ($key, $today, $lateDays): int {
                $found = LegacySubscription::query()->whereKey($key)->first();
                if ($found === null || $found->provider_reference === null || ! $this->locks->acquireForTransaction(LegacySubscriptionReportTaker::lockOf($found->plugin_id, $found->provider_reference), self::LOCK_WAIT_SECONDS)) {
                    return 0;
                }
                $subscription = LegacySubscription::query()->whereKey($key)->lockForUpdate()->firstOrFail();
                $expected = $this->expectedOn($subscription);
                if ($expected === null || $today <= MembershipDetails::addDays($expected, $lateDays)) {
                    return 0;
                }
                $this->log->info('A legacy subscription\'s payment is late with no word from the payment company', ['legacySubscriptionId' => $subscription->public_id, 'expectedOn' => $expected]);

                return $this->open($subscription, $expected, null, true, $today, $lateDays) ? 1 : 0;
            });
        }

        return $opened;
    }

    /**
     * The day a subscription's next payment is expected: one interval after its last payment on record,
     * by the interval last reported or else its plan's term; null where no payment is on record.
     *
     * @param  LegacySubscription  $subscription  The subscription.
     */
    public function expectedOn(LegacySubscription $subscription): ?string
    {
        return self::expectedFrom($this->subscriptions->getDetails($subscription), fn (): ?int => $this->planMonths($subscription));
    }

    /**
     * The day each of some subscriptions' next payment is expected, as {@see expectedOn()} answers one, from what
     * their history says of them and their memberships: the plans read once, of those whose history gives no
     * interval.
     *
     * @param  list<LegacySubscription>  $subscriptions  The subscriptions.
     * @param  array<int, LegacySubscriptionDetails>  $details  What each one's history says, by its row key.
     * @param  array<int, Membership>  $memberships  The memberships they pay for, by row key; one not among them is not on file.
     * @return array<int, ?string> By the subscriptions' row keys, `Y-m-d`.
     */
    public function expectedOnEach(array $subscriptions, array $details, array $memberships): array
    {
        $planned = [];
        foreach ($subscriptions as $subscription) {
            $membership = $memberships[$subscription->membership_id] ?? null;
            if ($membership !== null && $details[$subscription->id]->lastPaymentOn !== null && $details[$subscription->id]->intervalMonths === null) {
                $planned[$membership->id] = $membership;
            }
        }
        $plans = $planned === [] ? [] : $this->plans->plansNow(array_values($planned));
        $expected = [];
        foreach ($subscriptions as $subscription) {
            $expected[$subscription->id] = self::expectedFrom($details[$subscription->id], static fn (): ?int => self::monthsOf($plans[$subscription->membership_id] ?? null));
        }

        return $expected;
    }

    /**
     * The day a next payment is expected, from what a subscription's history says: one interval after its last
     * payment, by the interval last reported or else its plan's term; null where no payment is on record.
     *
     * @param  LegacySubscriptionDetails  $details  What its history says.
     * @param  \Closure(): ?int  $planMonths  The months of its plan's term, asked only where its history gives no interval.
     */
    private static function expectedFrom(LegacySubscriptionDetails $details, \Closure $planMonths): ?string
    {
        if ($details->lastPaymentOn === null) {
            return null;
        }
        $months = $details->intervalMonths ?? $planMonths();

        return $months === null ? null : self::addMonths($details->lastPaymentOn, $months);
    }

    /**
     * Open the case of a term not paid, or write its shadow row.
     *
     * @param  LegacySubscription  $subscription  The subscription.
     * @param  string  $onDay  The day it was not paid, `Y-m-d`: the failure's, or the day a payment was expected.
     * @param  ?string  $reportId  The public id of the report of the failure; null for a payment that did not come.
     * @param  bool  $late  Whether no payment came, so only a term whose day has passed by the setting's days is followed up, and only once.
     * @param  ?string  $today  Today, `Y-m-d`, for a payment that did not come.
     * @param  int  $lateDays  The setting's days, for a payment that did not come.
     * @return bool Whether a case was opened or a shadow row written now.
     */
    private function open(LegacySubscription $subscription, string $onDay, ?string $reportId, bool $late, ?string $today = null, int $lateDays = 0): bool
    {
        if ($subscription->status() !== LegacySubscriptionStatus::Active || $this->subscriptions->isSecond($subscription)) {
            $this->log->info('A payment of a subscription that no longer pays for its membership was not made, and changes nothing', ['legacySubscriptionId' => $subscription->public_id]);

            return false;
        }
        $membership = $this->subscriptions->membershipInForce($subscription);
        if ($membership === null) {
            return false;
        }
        if ($membership->billed_by !== MembershipBiller::Here) {
            return $this->shadow->write($subscription, LegacyShadowRowType::CaseOpened, $onDay, null, $reportId);
        }
        if ($late) {
            $renews = $this->dueItems->nextRenewalOf($membership);
            if ($renews === null || $today === null || $today <= MembershipDetails::addDays($renews, $lateDays)) {
                return false;
            }
        }
        $payer = $this->dueItems->payerOf($membership);
        $line = $this->payments->termLine($membership, $payer, $subscription, $late ? $this->days->today() : $onDay);
        if ($line === null) {
            return false;
        }
        if ($late && RecoveryCaseLine::query()->where('invoice_line_id', $line->id)->exists()) {
            return false;
        }
        $case = $this->cases->open(new OpenRecoveryCaseRequest(InvoiceLineType::MembershipTerm, $membership->public_id, $payer->public_id, [$line->public_id], RecoveryCause::SubscriptionNotPaid));
        if ($case instanceof Refusal) {
            $this->log->warning('A case of a subscription not paid could not be opened', ['legacySubscriptionId' => $subscription->public_id, 'code' => $case->code->value]);

            return false;
        }
        $this->log->info('A case of a subscription not paid is open', ['legacySubscriptionId' => $subscription->public_id, 'recoveryCaseId' => $case]);

        return true;
    }

    /**
     * The months of the term of the plan a subscription's membership is on; null where it is not on file.
     *
     * @param  LegacySubscription  $subscription  The subscription.
     */
    private function planMonths(LegacySubscription $subscription): ?int
    {
        $membership = Membership::query()->whereKey($subscription->membership_id)->first();

        return self::monthsOf($membership === null ? null : $this->plans->now($membership));
    }

    /**
     * The months of a plan's term; null for no plan.
     *
     * @param  ?Plan  $plan  The plan.
     */
    private static function monthsOf(?Plan $plan): ?int
    {
        return match ($plan?->term) {
            PlanTerm::Monthly => 1,
            PlanTerm::Yearly => 12,
            null => null,
        };
    }

    /**
     * A day some months on, held to the last day of a shorter month: the one way a subscription's next
     * payment day is counted, here and in the comparison with the payment company's own.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  int  $months  How many months on, above nothing.
     */
    public static function addMonths(string $day, int $months): string
    {
        [$year, $month, $date] = array_map(intval(...), explode('-', $day));
        $index = $year * 12 + ($month - 1) + $months;
        $toYear = intdiv($index, 12);
        $toMonth = $index % 12 + 1;
        $last = (int) (new \DateTimeImmutable(sprintf('%04d-%02d-01', $toYear, $toMonth), new \DateTimeZone('UTC')))->format('t');

        return sprintf('%04d-%02d-%02d', $toYear, $toMonth, min($date, $last));
    }
}
