<?php

declare(strict_types=1);

namespace Tests\Feature\LegacySubscriptions;

use App\Contracts\Capabilities\SubscriptionReport;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Recovery\RecoveryCaseRepository;
use App\Enums\Integrations\SubscriptionReportType;
use App\Enums\LegacySubscriptions\LegacyShadowRowType;
use App\Enums\LegacySubscriptions\LegacySubscriptionStatus;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Recovery\RecoveryCause;
use App\Jobs\LegacySubscriptions\OpenLateLegacySubscriptionCases;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\Payment;
use App\Models\Ledger\Refund;
use App\Models\Ledger\RefundCredit;
use App\Models\Ledger\RefundLine;
use App\Models\LegacySubscriptions\HeldPayment;
use App\Models\Memberships\Membership;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Models\Recovery\RecoveryCase;
use App\Models\Recovery\RecoveryHold;
use App\Services\Billing\ComingCharges;
use App\Services\LegacySubscriptions\LegacyShadowRows;
use App\Services\LegacySubscriptions\LegacySubscriptionHold;
use App\Services\LegacySubscriptions\LegacySubscriptionPayments;
use App\Services\LegacySubscriptions\LegacySubscriptionRefunds;
use App\Services\LegacySubscriptions\LegacySubscriptionReportTaker;
use App\Services\LegacySubscriptions\LegacySubscriptionsNotPaid;
use App\Services\Notifications\SequenceStepSends;
use App\Services\Recovery\RecoveryCaseService;
use App\Services\Recovery\RecoveryHolds;
use App\Services\Recovery\RecoveryNotices;
use App\Services\Recovery\RecoveryReader;
use App\Support\ActedBy;
use App\Support\Billing\BillingSettings;
use App\Support\LegacySubscriptions\LegacySubscriptionSettings;
use App\Support\Memberships\Money;
use App\Support\Scheduling\SchedulableJobs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\DB;
use Psr\Clock\ClockInterface;
use Tests\Feature\Billing\MembershipTermDays;
use Tests\Support\FakeActorContext;

/**
 * What the core does with a subscription's reports other than a payment received, through the door and
 * the worker (docs/design.md PAY-56, PAY-58, PAY-59, INT-16, MIG-37, D223): a refund or a reversal recorded
 * against its payment, the credit first, once for each refund, with the paid-through day kept, or recorded
 * when a payment that came after it arrives, and a held payment marked given back; a payment that failed
 * or was skipped opening one case of the subscription's own cause and sequence, which charges nothing and
 * is recovered by the payment that follows; a payment that did not come doing the same from the daily
 * run, once; an end marking the subscription ended and lifting its hold, billing a payer with a saved
 * method from the next term, sending nothing at the end, and telling a payer with no method that can be
 * charged ahead of the renewal that follows (PAY-20); a failure or an end older than a
 * payment changing nothing; and, while the import source bills the membership, a shadow row for each
 * and nothing in the ledger.
 */
final class LegacySubscriptionOtherReportsTest extends LegacySubscriptionsTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->swap(RecoveryCaseRepository::class, $this->app->make(RecoveryCaseService::class));
        foreach ([LegacySubscriptionsNotPaid::class, LegacySubscriptionReportTaker::class] as $service) {
            $this->app->forgetInstance($service);
        }
    }

    public function test_a_refund_is_recorded_against_its_payment_credit_first_once_and_keeps_the_paid_through_day(): void
    {
        ['membership' => $membership, 'email' => $email] = $this->member(2500);
        $this->send($this->paymentReport('I-SUB-REFUND', 'PAY-REFUND', 3100, $email));
        $paidThrough = $this->paidThrough($membership);
        $payment = $this->payment('PAY-REFUND');

        $refund = $this->refundReport('I-SUB-REFUND', 'PAY-REFUND', 'REFUND-ONE', 600);
        $this->send($refund);
        $this->send($refund);

        $row = $this->stored(Refund::class)->where('payment_id', $payment->id)->sole();
        $this->assertSame('subscriptionRefund:'.$this->plugin->id->value.':PAY-REFUND:REFUND-ONE', $row->reference);
        $this->assertSame(600, (int) $this->stored(RefundCredit::class)->where('refund_id', $row->id)->sum('amount'), 'The credit the payment left is taken first.');
        $this->assertSame(0, $this->stored(RefundLine::class)->where('refund_id', $row->id)->count());
        $this->assertSame($paidThrough, $this->paidThrough($membership), 'The paid-through day stays.');

        $this->send($this->refundReport('I-SUB-REFUND', 'PAY-REFUND', 'REFUND-TWO', 2500));
        $this->assertSame(2, $this->stored(Refund::class)->where('payment_id', $payment->id)->count(), 'A second refund of one payment is recorded too.');
        $this->assertSame($paidThrough, $this->paidThrough($membership));
    }

    public function test_a_reversal_that_names_no_amount_gives_back_the_whole_payment(): void
    {
        ['email' => $email] = $this->member();
        $this->send($this->paymentReport('I-SUB-REVERSED', 'PAY-REVERSED', 2500, $email));

        $this->send(new SubscriptionReport(SubscriptionReportType::Refunded, 'I-SUB-REVERSED', $this->now(), 'PAY-REVERSED', 'Reversed'));

        $row = $this->stored(Refund::class)->where('payment_id', $this->payment('PAY-REVERSED')->id)->sole();
        $this->assertSame(2500, (int) $this->stored(RefundLine::class)->where('refund_id', $row->id)->sum('amount') + $row->unapplied_amount);
    }

    public function test_a_refund_that_arrives_before_its_payment_is_recorded_when_the_payment_is(): void
    {
        ['email' => $email] = $this->member();
        $this->send($this->paymentReport('I-SUB-EARLY', 'PAY-EARLY-1', 2500, $email));

        $this->send($this->refundReport('I-SUB-EARLY', 'PAY-EARLY-2', 'REFUND-EARLY', 2500));
        $this->assertSame(0, $this->stored(Refund::class)->where('reference', 'like', 'subscriptionRefund:%:PAY-EARLY-2:%')->count(), 'Nothing is recorded before its payment.');

        $this->send($this->paymentReport('I-SUB-EARLY', 'PAY-EARLY-2', 2500, $email, $this->now()->modify('-1 hour')));

        $this->assertSame(1, $this->stored(Refund::class)->where('payment_id', $this->payment('PAY-EARLY-2')->id)->count());
    }

    public function test_a_refund_of_a_held_payment_marks_it_given_back(): void
    {
        $this->send($this->paymentReport('I-SUB-HELD', 'PAY-HELD', 2500, 'nobody-'.$this->ids->next()->value.'@example.org'));
        $held = $this->stored(HeldPayment::class)->where('payment_reference', 'PAY-HELD')->sole();
        $this->assertNotNull($this->unmatchedItem($held->public_id));

        $this->send($this->refundReport('I-SUB-HELD', 'PAY-HELD', 'REFUND-HELD', 2500));

        $this->assertNotNull($this->stored(HeldPayment::class)->whereKey($held->id)->sole()->given_back_at);
        $this->assertNull($this->unmatchedItem($held->public_id), 'It leaves the list of unmatched payments.');
        $this->assertSame(0, $this->stored(Refund::class)->where('reference', 'like', 'subscriptionRefund:%:PAY-HELD:%')->count());
    }

    public function test_a_failed_payment_opens_one_case_of_its_own_cause_that_charges_nothing_and_the_next_payment_recovers_it(): void
    {
        ['person' => $person, 'membership' => $membership, 'email' => $email] = $this->member();
        $this->send($this->paymentReport('I-SUB-FAIL', 'PAY-FAIL-1', 2500, $email, $this->now()->modify('-1 hour')));
        $charges = $this->stored(Charge::class)->count();

        $this->send($this->failedReport('I-SUB-FAIL', 'TRACK-FAIL-1'));
        $this->send($this->failedReport('I-SUB-FAIL', 'TRACK-FAIL-2'));

        $case = $this->stored(RecoveryCase::class)->where('for_record', $membership->public_id)->sole();
        $this->assertSame([RecoveryCause::SubscriptionNotPaid, null], [$case->cause, $case->failed_charge_id]);
        $this->assertSame(['waiting'], array_slice($this->app->make(SequenceStepSends::class)->statesOf(RecoveryNotices::LEGACY_SUBSCRIPTION, $case->public_id), 0, 1), 'The subscription\'s own sequence runs.');
        $this->assertSame([], $this->app->make(SequenceStepSends::class)->statesOf(RecoveryNotices::DUES, $case->public_id));
        $this->assertCount(2, $this->renewals($person), 'The term not paid is invoiced once.');
        $this->assertTrue($this->app->make(RecoveryReader::class)->stillOwed($case));
        $this->assertSame($charges, $this->stored(Charge::class)->count(), 'Nothing is charged or retried.');

        $this->send($this->paymentReport('I-SUB-FAIL', 'PAY-FAIL-2', 2500, $email));

        $this->assertCount(2, $this->renewals($person), 'The payment that follows pays the line not paid.');
        $this->assertFalse($this->app->make(RecoveryReader::class)->stillOwed($case), 'The case is recovered.');
    }

    public function test_a_case_of_a_subscription_not_paid_that_is_held_and_released_resumes_its_own_sequence(): void
    {
        ['membership' => $membership, 'email' => $email] = $this->member();
        $this->send($this->paymentReport('I-SUB-RESUME', 'PAY-RESUME-1', 2500, $email, $this->now()->modify('-1 hour')));
        $this->send($this->failedReport('I-SUB-RESUME', 'TRACK-RESUME-1'));
        $case = $this->stored(RecoveryCase::class)->where('for_record', $membership->public_id)->sole();
        $admin = $this->payer(null);
        $holds = $this->app->make(RecoveryHolds::class);

        $released = $this->actors->actingAs(FakeActorContext::person(), fn (): mixed => DB::transaction(function () use ($holds, $case, $admin): mixed {
            $this->assertInstanceOf(RecoveryHold::class, $holds->hold($case, ActedBy::person($admin), 'The member said they would pay at the company.'));

            return $holds->release($case, ActedBy::person($admin));
        }));

        $this->assertInstanceOf(RecoveryHold::class, $released);
        $sends = $this->app->make(SequenceStepSends::class);
        $this->assertSame(['waiting'], array_slice($sends->statesOf(RecoveryNotices::LEGACY_SUBSCRIPTION, $released->public_id), 0, 1), 'The case resumes the subscription\'s own sequence.');
        $this->assertSame([], $sends->statesOf(RecoveryNotices::DUES, $released->public_id), 'The dues sequence does not start for it.');
    }

    public function test_a_failure_older_than_a_payment_on_record_changes_nothing(): void
    {
        ['person' => $person, 'membership' => $membership, 'email' => $email] = $this->member();
        $this->send($this->paymentReport('I-SUB-STALE', 'PAY-STALE', 2500, $email));

        $this->send($this->failedReport('I-SUB-STALE', 'TRACK-STALE', $this->now()->modify('-2 days')));

        $this->assertSame(0, $this->stored(RecoveryCase::class)->where('for_record', $membership->public_id)->count());
        $this->assertCount(1, $this->renewals($person));
    }

    public function test_a_payment_that_does_not_come_opens_one_case_from_the_daily_run_once_late_past_the_setting(): void
    {
        ['person' => $person, 'membership' => $membership, 'email' => $email, 'today' => $today] = $this->member();
        $this->send($this->paymentReport('I-SUB-LATE', 'PAY-LATE', 2500, $email));
        $expected = self::monthAfter($today);
        $this->assertSame($expected, $this->notPaid()->expectedOn($this->subscription('I-SUB-LATE')), 'One interval after the last payment.');

        $this->onDay(MembershipTermDays::after($expected, LegacySubscriptionSettings::DEFAULT_LATE_DAYS));
        $this->runLateJob();
        $this->assertSame(0, $this->stored(RecoveryCase::class)->where('for_record', $membership->public_id)->count(), 'Not before the setting\'s days have passed.');

        $this->onDay(MembershipTermDays::after($expected, LegacySubscriptionSettings::DEFAULT_LATE_DAYS + 1));
        $this->runLateJob();
        $this->runLateJob();

        $case = $this->stored(RecoveryCase::class)->where('for_record', $membership->public_id)->sole();
        $this->assertSame(RecoveryCause::SubscriptionNotPaid, $case->cause);
        $this->assertCount(2, $this->renewals($person), 'The late term is invoiced once.');
    }

    public function test_the_daily_run_is_scheduled_daily_and_takes_no_parameters(): void
    {
        $this->assertContains(OpenLateLegacySubscriptionCases::class, $this->app->make(SchedulableJobs::class)->all());
        $expressions = [];
        foreach ($this->app->make(Schedule::class)->events() as $event) {
            if ($event->description === OpenLateLegacySubscriptionCases::key()) {
                $expressions[] = $event->expression;
            }
        }
        $this->assertSame(['0 0 * * *'], $expressions);
        $this->assertSame([], OpenLateLegacySubscriptionCases::parameters());
    }

    public function test_an_end_with_a_saved_method_lifts_the_hold_and_sends_nothing(): void
    {
        ['person' => $person, 'membership' => $membership, 'email' => $email, 'today' => $today] = $this->member();
        $this->savedFake($person, $this->plugin);
        $this->send($this->paymentReport('I-SUB-MOVED', 'PAY-MOVED', 2500, $email, $this->now()->modify('-1 hour')));
        $this->assertNotSame([], $this->app->make(LegacySubscriptionHold::class)->getReasons([['membership' => $membership, 'onDay' => $today]]));
        $steps = DB::table('notification_step_sends')->count();

        $at = $this->now();
        $this->send(new SubscriptionReport(SubscriptionReportType::Ended, 'I-SUB-MOVED', $at, providerStatus: 'subscr_cancel'));
        $this->send(new SubscriptionReport(SubscriptionReportType::Ended, 'I-SUB-MOVED', $at->modify('+1 hour'), providerStatus: 'subscr_eot'));

        $subscription = $this->subscription('I-SUB-MOVED');
        $this->assertSame([LegacySubscriptionStatus::Ended, $at->getTimestamp()], [$subscription->status(), $subscription->ended_at?->getTimestamp()], 'It ended at the company\'s own time, the first report of it.');
        $this->assertSame([], $this->app->make(LegacySubscriptionHold::class)->getReasons([['membership' => $membership, 'onDay' => $today]]), 'The hold lifts.');
        $this->assertSame($steps, DB::table('notification_step_sends')->count(), 'Nothing is sent to a payer whose method can be charged.');
        $this->assertNull($this->freshMembership($membership)->canceled_at, 'An end is not taken as resigning.');
    }

    public function test_an_end_with_no_saved_method_sends_nothing_and_its_payer_is_told_ahead_of_the_renewal(): void
    {
        ['person' => $person, 'membership' => $membership, 'email' => $email, 'today' => $today] = $this->member();
        $this->send($this->paymentReport('I-SUB-NONE', 'PAY-NONE', 2500, $email, $this->now()->modify('-1 hour')));
        $this->settings->set(BillingSettings::CARD_EXPIRY_NOTICE_DAYS, 40);
        $this->announce();
        $this->assertSame(0, $this->noMethodAnnouncements($person), 'A renewal the subscription holds is not told.');
        $steps = DB::table('notification_step_sends')->count();
        $told = count($this->notifier->sent);
        $messages = DB::table('messages')->where('person_id', $person->id)->count();

        $this->send(new SubscriptionReport(SubscriptionReportType::Ended, 'I-SUB-NONE', $this->now(), providerStatus: 'subscr_cancel'));

        $this->assertSame(LegacySubscriptionStatus::Ended, $this->subscription('I-SUB-NONE')->status());
        $this->assertSame([], $this->app->make(LegacySubscriptionHold::class)->getReasons([['membership' => $membership, 'onDay' => $today]]), 'The hold lifts.');
        $this->assertNull($this->freshMembership($membership)->canceled_at, 'An end is not taken as resigning.');
        $this->assertSame($steps, DB::table('notification_step_sends')->count(), 'Nothing is sent at the end.');
        $this->assertSame($told, count($this->notifier->sent), 'No notice is sent at the end.');
        $this->assertSame($messages, DB::table('messages')->where('person_id', $person->id)->count(), 'No message is the payer\'s at the end.');
        $this->announce();
        $this->assertSame(1, $this->noMethodAnnouncements($person), 'The payer is told ahead of the renewal that follows.');
    }

    public function test_an_end_older_than_a_payment_on_record_changes_nothing(): void
    {
        ['membership' => $membership, 'email' => $email, 'today' => $today] = $this->member();
        $this->send($this->paymentReport('I-SUB-LATE-END', 'PAY-LATE-END', 2500, $email));

        $this->send(new SubscriptionReport(SubscriptionReportType::Ended, 'I-SUB-LATE-END', $this->now()->modify('-2 days'), providerStatus: 'subscr_cancel'));

        $this->assertSame(LegacySubscriptionStatus::Active, $this->subscription('I-SUB-LATE-END')->status());
        $this->assertNotSame([], $this->app->make(LegacySubscriptionHold::class)->getReasons([['membership' => $membership, 'onDay' => $today]]));
    }

    public function test_while_the_import_source_bills_each_report_writes_a_shadow_row_and_nothing_to_the_ledger(): void
    {
        ['person' => $person, 'membership' => $membership, 'email' => $email, 'today' => $today] = $this->member();
        $this->app->make(MembershipRepository::class)->changeBiller($membership, MembershipBiller::ImportSource);
        $before = $this->ledgerCounts($person);

        $this->send($this->paymentReport('I-SUB-SHADOW', 'PAY-SHADOW', 2500, $email, $this->now()->modify('-1 hour')));
        $this->send($this->refundReport('I-SUB-SHADOW', 'PAY-SHADOW', 'REFUND-SHADOW', 1000));
        $this->send($this->failedReport('I-SUB-SHADOW', 'TRACK-SHADOW'));
        $this->send(new SubscriptionReport(SubscriptionReportType::Ended, 'I-SUB-SHADOW', $this->now()->modify('+1 hour'), providerStatus: 'subscr_cancel'));
        $this->send(new SubscriptionReport(SubscriptionReportType::Ended, 'I-SUB-SHADOW', $this->now()->modify('+1 hour'), providerStatus: 'subscr_cancel'));

        $subscription = $this->subscription('I-SUB-SHADOW');
        $rows = $this->app->make(LegacyShadowRows::class)->of($subscription->public_id);
        $this->assertSame(
            [LegacyShadowRowType::PaymentRecorded, LegacyShadowRowType::RefundRecorded, LegacyShadowRowType::CaseOpened, LegacyShadowRowType::Ended],
            array_map(static fn (array $row): LegacyShadowRowType => $row['type'], $rows),
        );
        $this->assertEquals([new Money(2500, self::CURRENCY), $today], [$rows[0]['amount'], $rows[0]['onDay']]);
        $this->assertSame($before, $this->ledgerCounts($person), 'A shadow row writes nothing to the ledger.');
        $this->assertSame(0, $this->stored(RecoveryCase::class)->where('for_record', $membership->public_id)->count());
        $this->assertSame(LegacySubscriptionStatus::Active, $subscription->status(), 'Nothing else is done.');
    }

    public function test_a_payment_that_does_not_come_while_the_import_source_bills_writes_one_shadow_row(): void
    {
        ['membership' => $membership, 'email' => $email, 'today' => $today] = $this->member();
        $this->send($this->paymentReport('I-SUB-SHADOW-LATE', 'PAY-SHADOW-LATE', 2500, $email));
        $this->app->make(MembershipRepository::class)->changeBiller($this->freshMembership($membership), MembershipBiller::ImportSource);

        $this->onDay(MembershipTermDays::after(self::monthAfter($today), LegacySubscriptionSettings::DEFAULT_LATE_DAYS + 1));
        $this->runLateJob();
        $this->runLateJob();

        $rows = $this->app->make(LegacyShadowRows::class)->of($this->subscription('I-SUB-SHADOW-LATE')->public_id);
        $this->assertSame([[LegacyShadowRowType::CaseOpened, self::monthAfter($today), null]], array_map(static fn (array $row): array => [$row['type'], $row['onDay'], $row['reportId']], $rows));
        $this->assertSame(0, $this->stored(RecoveryCase::class)->where('for_record', $membership->public_id)->count());
    }

    /**
     * Now, by the test's clock.
     */
    private function now(): \DateTimeImmutable
    {
        return $this->app->make(ClockInterface::class)->now();
    }

    /**
     * A report of a refund.
     *
     * @param  string  $subscriptionKey  The company's id for the subscription.
     * @param  string  $paymentReference  The company's id for the payment it gives back from.
     * @param  string  $refundReference  The company's id for the refund.
     * @param  int  $amount  How much, in minor units.
     */
    private function refundReport(string $subscriptionKey, string $paymentReference, string $refundReference, int $amount): SubscriptionReport
    {
        return new SubscriptionReport(SubscriptionReportType::Refunded, $subscriptionKey, $this->now(), $paymentReference, 'Refunded', new Money($amount, self::CURRENCY), refundReference: $refundReference);
    }

    /**
     * A report of a payment that failed.
     *
     * @param  string  $subscriptionKey  The company's id for the subscription.
     * @param  string  $paymentReference  The company's id for the attempt.
     * @param  ?\DateTimeImmutable  $at  When; now when null.
     */
    private function failedReport(string $subscriptionKey, string $paymentReference, ?\DateTimeImmutable $at = null): SubscriptionReport
    {
        return new SubscriptionReport(SubscriptionReportType::PaymentFailed, $subscriptionKey, $at ?? $this->now(), $paymentReference, 'Failed', new Money(2500, self::CURRENCY));
    }

    /**
     * The ledger's payment of a payment the company took, failing where there is none.
     *
     * @param  string  $paymentReference  The company's id for the payment.
     */
    private function payment(string $paymentReference): Payment
    {
        return $this->stored(Payment::class)->where('reference', LegacySubscriptionPayments::reference($this->plugin, $paymentReference))->sole();
    }

    /**
     * How many invoices, payments and refunds the ledger holds of a payer.
     *
     * @param  Person  $payer  The payer.
     * @return array{int, int, int}
     */
    private function ledgerCounts(Person $payer): array
    {
        $payments = $this->stored(Payment::class)->where('payer_person_id', $payer->id)->pluck('id')->all();

        return [
            $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->count(),
            count($payments),
            $this->stored(Refund::class)->whereIn('payment_id', $payments)->count(),
        ];
    }

    /**
     * The membership as it is on record now.
     *
     * @param  Membership  $membership  The membership.
     */
    private function freshMembership(Membership $membership): Membership
    {
        return $this->stored(Membership::class)->whereKey($membership->id)->sole();
    }

    /**
     * The daily run's service.
     */
    private function notPaid(): LegacySubscriptionsNotPaid
    {
        $this->app->forgetInstance(LegacySubscriptionsNotPaid::class);

        return $this->app->make(LegacySubscriptionsNotPaid::class);
    }

    /**
     * Run the daily job, as the scheduler does.
     */
    private function runLateJob(): void
    {
        foreach ([LegacySubscriptionRefunds::class, LegacySubscriptionsNotPaid::class] as $service) {
            $this->app->forgetInstance($service);
        }
        $this->actors->actingAs(FakeActorContext::job('scheduledJob:'.OpenLateLegacySubscriptionCases::key()), fn (): mixed => $this->app->call([new OpenLateLegacySubscriptionCases, 'handle']));
    }

    /**
     * The same day of the month after, which the tests' days, each a 15th, always have.
     *
     * @param  string  $day  The day, `Y-m-d`.
     */
    private static function monthAfter(string $day): string
    {
        return (new \DateTimeImmutable($day, new \DateTimeZone('UTC')))->modify('+1 month')->format('Y-m-d');
    }

    /**
     * Run the daily announcer of coming charges, as the scheduler does.
     */
    private function announce(): void
    {
        $this->actors->actingAs(FakeActorContext::job('scheduledJob:billing.announceComingCharges'), fn (): array => $this->app->make(ComingCharges::class)->announce());
    }

    /**
     * How many times a payer was told they hold no method that can be charged before a renewal.
     *
     * @param  Person  $payer  The payer.
     */
    private function noMethodAnnouncements(Person $payer): int
    {
        return DB::table('coming_charge_announcements')->where('type', 'noSavedMethod')->where('subject_id', $payer->public_id)->count();
    }
}
