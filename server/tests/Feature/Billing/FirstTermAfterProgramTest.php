<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\Capabilities\PaymentReport;
use App\Contracts\Capabilities\PaymentReports;
use App\Contracts\HookAnnouncer;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Integrations\PaymentDisputeState;
use App\Enums\Integrations\PaymentReportType;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PeriodSource;
use App\Enums\Memberships\PlanTerm;
use App\Jobs\Memberships\StartFirstTerms;
use App\Jobs\Memberships\StartFirstTermsOfPlan;
use App\Listeners\Memberships\StartFirstTermOnProgramCompleted;
use App\Models\Billing\AccountBillingDay;
use App\Models\Certifications\Certification;
use App\Models\Ledger\Credit;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceAdjustment;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Membership;
use App\Models\Memberships\MembershipPeriod;
use App\Models\Memberships\MembershipPeriodCorrection;
use App\Models\Memberships\MembershipPlanChange;
use App\Models\Memberships\Plan;
use App\Models\PaymentReports\RefundOrder;
use App\Models\Payments\Charge;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Services\Billing\BillingDays;
use App\Services\Billing\FirstTermInvoices;
use App\Services\Billing\MembershipDueItems;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Integrations\PluginRegistry;
use App\Services\Memberships\FirstTermNotices;
use App\Services\Memberships\FirstTerms;
use App\Services\Memberships\FirstTermStarts;
use App\Services\Memberships\MembershipNotices;
use App\Services\Memberships\MembershipService;
use App\Services\Memberships\PlanService;
use App\Services\Memberships\PresentTerms;
use App\Services\PaymentReports\RefundOrders;
use App\Services\PaymentReports\RefundWorker;
use App\Services\Tasks\Details\MembersWithoutAccessYet;
use App\Support\ActedBy;
use App\Support\Billing\BillingRun;
use App\Support\Certifications\CertificationDetails;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\MembershipSettings;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\NewPlan;
use App\Support\Memberships\PlanChange;
use App\Support\Memberships\UnusedPart;
use App\Support\Refusal;
use App\Support\Tasks\TaskDetails;
use Carbon\CarbonImmutable;
use Database\Fixtures\ProgramFixture;
use Illuminate\Support\Facades\DB;
use Tests\Feature\Memberships\OwnMembershipToEnd;
use Tests\Support\FakeActorContext;
use Tests\Support\Integrations\FakePaymentGateway;

/**
 * A plan whose first term starts after a program (docs/design.md MEM-24, PAY-5, PAY-7, PAY-33, MEM-2, MEM-7,
 * MEM-9, MEM-11, QUE-3): its first term is paid with no last day, so the member stands pending, a member for
 * classes and events alone, is paid through no day, has no billing day and is billed nothing. The term starts
 * once, on the day the holder completes the program or on the day the limit runs out, whichever comes first, with
 * the correction of the span and the billing day written together and announced once, the membership's start
 * with it; from then on it stands good and renews as any membership does. With no limit set, only the program
 * starts it. A cancel during the wait ends the membership at once and gives the first term's payment back
 * whole, to the method that paid where it can take it and as credit otherwise; a change of plan and a place on
 * another payer's plan are refused until the start. A member started at the limit is a task until they
 * complete the program or the membership ends.
 */
final class FirstTermAfterProgramTest extends BillingTestCase
{
    use OwnMembershipToEnd;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // Every part announces to the one recorder the memberships' base binds, and the memberships are read
        // afresh, so they use this test's announcer and settings.
        $this->swap(HookAnnouncer::class, $this->hooks);
        foreach ([MembershipService::class, MembershipRepository::class, FirstTermInvoices::class, FirstTerms::class, FirstTermStarts::class, CertificationHoldings::class] as $kept) {
            $this->app->forgetInstance($kept);
        }
    }

    public function test_a_first_term_that_waits_is_pending_paid_through_no_day_with_no_billing_day_and_its_read_names_the_program_and_the_latest_day(): void
    {
        $from = $this->billingToday();
        [$program] = $this->orientation();
        $payer = $this->payer();
        $membership = $this->waitingFirstTerm($payer, $this->planAfter($program), $from);

        $span = $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->sole();
        $this->assertSame([$from, null, PeriodSource::Payment], [$span->starts_on, $span->paid_through, $span->recorded_by]);
        $status = $this->app->make(MembershipStatuses::class)->getStatusNow($payer);
        $this->assertSame([MembershipStatus::Pending, true, true, null], [$status->status, $status->firstTermWaits, $status->isSessionMember(), $status->paidThrough], 'Pending until the term starts, a member for events meanwhile.');
        $this->assertNull($this->app->make(BillingDays::class)->forMembership($membership), 'No billing day is begun.');
        [, $own] = $this->signedIn(person: $payer);
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $own)->assertStatus(200)
            ->assertJsonPath('status', 'pending')->assertJsonPath('startedOn', $from)->assertJsonPath('paidThrough', null)
            ->assertJsonPath('firstTermStartsAfterProgram.id', $program->public_id)->assertJsonPath('firstTermStartsAfterProgram.name', $program->name)
            ->assertJsonPath('firstTermStartsBy', MembershipDetails::addDays($from, MembershipSettings::DEFAULT_FIRST_TERM_STARTS_WITHIN_DAYS));
    }

    public function test_completing_the_program_starts_the_term_on_the_day_of_the_grant_once_and_tells_the_payer(): void
    {
        $from = $this->billingToday();
        [$program, $certification] = $this->orientation();
        $payer = $this->payer();
        $plan = $this->planAfter($program);
        $membership = $this->waitingFirstTerm($payer, $plan, $from);
        $this->onDay(MembershipDetails::addDays($from, 9));
        $grantedOn = MembershipDetails::addDays($from, 9);
        $hook = $this->grant($payer, $certification);
        // The worker runs the listener the next day; the term starts on the grant's day.
        $this->onDay(MembershipDetails::addDays($from, 10));

        $this->listen($hook);
        $this->listen($hook);

        $paidThrough = MembershipDetails::addDays(CarbonImmutable::parse($grantedOn)->addMonthNoOverflow()->format('Y-m-d'), -1);
        $correction = $this->stored(MembershipPeriodCorrection::class)->whereIn('membership_period_id', $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->select('id'))->sole();
        $this->assertSame([$paidThrough, PeriodSource::ProgramCompleted], [$correction->paid_through, $correction->recorded_by]);
        $this->assertSame([$grantedOn], $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->pluck('counted_from')->all(), 'One billing day, from the start.');
        $this->assertSame($paidThrough, $this->app->make(MembershipStatuses::class)->getDetailsByMembership([$membership])[$membership->id]->paidThrough());
        $started = $this->announced(HookName::MembershipFirstTermStarted, $membership->public_id);
        $this->assertCount(1, $started, 'Announced once.');
        $this->assertCount(1, $this->announced(HookName::MembershipStarted, $membership->public_id), 'The membership starts with its term, once.');
        $this->assertSame(MembershipStatus::Good, $this->app->make(MembershipStatuses::class)->getStatusNow($payer)->status, 'Good from the start.');
        $this->assertSame(['startsOn' => $grantedOn, 'paidThrough' => $paidThrough, 'startedBy' => 'programCompleted'], array_intersect_key($started[0], array_flip(['startsOn', 'paidThrough', 'startedBy'])));

        $targets = $this->app->make(FirstTermNotices::class)->getTargets(FirstTermNotices::entries()[0], $this->hookOf(HookName::MembershipFirstTermStarted, $started[0]));
        $this->assertNotSame([], $targets);
        $this->assertSame($payer->id, $targets[0]->recipient->person?->id, 'The payer is told.');
        $this->assertSame(['term' => 'month', 'startsOn' => $grantedOn, 'paidThrough' => $paidThrough, 'nextDueOn' => MembershipDetails::addDays($paidThrough, 1)], array_intersect_key($targets[0]->parameters, array_flip(['term', 'startsOn', 'paidThrough', 'nextDueOn'])));
        [, $own] = $this->signedIn(person: $payer);
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $own)->assertStatus(200)
            ->assertJsonPath('paidThrough', $paidThrough)->assertJsonPath('firstTermStartsAfterProgram', null)->assertJsonPath('firstTermStartsBy', null);
    }

    public function test_on_a_households_plan_the_holders_completion_starts_the_term_and_another_adults_does_not(): void
    {
        $from = $this->billingToday();
        [$program, $certification] = $this->orientation();
        ['household' => $household, 'payer' => $holder, 'adult' => $adult] = $this->people->household();
        $plan = $this->planAfter($program, people: 4);
        $membership = $this->waitingFirstTerm($holder, $plan, $from, $household);

        $this->listen($this->grant($adult, $certification));
        $this->assertSame(0, $this->corrections($membership), 'Another adult\'s completion starts nothing.');

        $this->listen($this->grant($holder, $certification));
        $this->assertSame(1, $this->corrections($membership));
    }

    public function test_on_a_households_plan_each_person_with_a_place_is_announced_as_started_when_the_term_starts_once(): void
    {
        $from = $this->billingToday();
        [$program, $certification] = $this->orientation();
        ['household' => $household, 'payer' => $holder, 'adult' => $adult, 'minor' => $minor] = $this->people->household();
        $membership = $this->waitingFirstTerm($holder, $this->planAfter($program, people: 4), $from, $household);
        $this->assertSame([], $this->announced(HookName::MembershipStarted, $membership->public_id), 'Nobody starts while the term waits.');

        $hook = $this->grant($holder, $certification);
        $this->listen($hook);
        $this->listen($hook);

        $started = array_column($this->announced(HookName::MembershipStarted, $membership->public_id), 'personId');
        $this->assertEqualsCanonicalizing([$holder->public_id, $adult->public_id, $minor->public_id], $started, 'Each person on the plan is told once, so each is welcomed and invited.');
        $this->assertCount(3, $this->announced(HookName::MembershipJoined, $membership->public_id), 'Joined with the start where it was not announced at payment, once each.');
    }

    public function test_a_plan_whose_program_is_cleared_during_the_wait_starts_the_term_that_day_as_completed(): void
    {
        $from = $this->billingToday();
        [$program] = $this->orientation();
        $plan = $this->planAfter($program);
        $membership = $this->waitingFirstTerm($this->payer(), $plan, $from);
        $cleared = MembershipDetails::addDays($from, 7);
        $this->onDay($cleared);

        $this->assertInstanceOf(Plan::class, $this->app->make(PlanService::class)->change($plan, new PlanChange(changesFirstTermProgram: true, firstTermProgramId: null)));
        $pushed = DB::table('jobs')->where('payload', 'like', '%StartFirstTermsOfPlan%')->get(['id', 'payload'])->all();
        $this->assertCount(1, $pushed, 'The change pushes the start once.');
        $command = unserialize((string) (json_decode((string) $pushed[0]->payload, true, 512, JSON_THROW_ON_ERROR)['data']['command'] ?? ''), ['allowed_classes' => [StartFirstTermsOfPlan::class]]);
        $this->assertInstanceOf(StartFirstTermsOfPlan::class, $command);
        $this->actors->actingAs(FakeActorContext::job('queuedJob:memberships'), fn (): mixed => $this->app->call([$command, 'handle']));
        $this->onDay(MembershipDetails::addDays($cleared, 1));
        $this->runJob();

        $paidThrough = MembershipDetails::addDays(CarbonImmutable::parse($cleared)->addMonthNoOverflow()->format('Y-m-d'), -1);
        $correction = $this->stored(MembershipPeriodCorrection::class)->whereIn('membership_period_id', $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->select('id'))->sole();
        $this->assertSame([$paidThrough, PeriodSource::ProgramCompleted], [$correction->paid_through, $correction->recorded_by], 'No program named counts as completed, on the day it was cleared, once.');
        $this->assertSame([$cleared], $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->pluck('counted_from')->all());
    }

    public function test_the_limit_starts_the_term_on_the_day_the_job_finds_it_due_never_earlier_and_the_member_is_a_task_until_they_complete_the_program(): void
    {
        $from = $this->billingToday();
        [$program, $certification] = $this->orientation();
        $plan = $this->planAfter($program);
        $first = $this->payer();
        $second = $this->payer();
        // The late one's limit runs out three days before the day the job first runs after it: it starts that day, never earlier.
        $late = $this->waitingFirstTerm($second, $plan, $from);
        $this->onDay(MembershipDetails::addDays($from, 3));
        $onTime = $this->waitingFirstTerm($first, $plan, MembershipDetails::addDays($from, 3));
        $lateDay = MembershipDetails::addDays($from, MembershipSettings::DEFAULT_FIRST_TERM_STARTS_WITHIN_DAYS);
        $limitDay = MembershipDetails::addDays($lateDay, 3);

        $this->onDay(MembershipDetails::addDays($limitDay, -1));
        $this->assertSame(0, $this->corrections($onTime));
        $this->onDay($limitDay);
        $this->runJob();
        $this->runJob();

        foreach ([[$onTime, $limitDay], [$late, $limitDay]] as [$membership, $day]) {
            $paidThrough = MembershipDetails::addDays(CarbonImmutable::parse($day)->addMonthNoOverflow()->format('Y-m-d'), -1);
            $correction = $this->stored(MembershipPeriodCorrection::class)->whereIn('membership_period_id', $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->select('id'))->sole();
            $this->assertSame([$paidThrough, PeriodSource::LimitReached], [$correction->paid_through, $correction->recorded_by], 'On the day the job found it due.');
            $this->assertSame([$day], $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->pluck('counted_from')->all());
        }
        $tasks = $this->app->make(MembersWithoutAccessYet::class);
        $this->assertEqualsCanonicalizing([$first->public_id, $second->public_id], array_values(array_intersect([$first->public_id, $second->public_id], array_map(static fn (TaskDetails $task): string => $task->recordId->value, $tasks->list()))));
        $task = $tasks->find($first->publicId());
        $this->assertInstanceOf(TaskDetails::class, $task);
        $this->assertSame([$onTime->public_id, $plan->public_id, $program->public_id], [$task->firstTerm?->membershipId->value, $task->firstTerm?->plan->id->value, $task->firstTerm?->program->id->value]);

        $this->grant($first, $certification);
        $this->assertNull($tasks->find($first->publicId()), 'Completing the program takes them off.');
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(MembershipRepository::class)->end($late, null, 'Moved away.', ActedBy::person($this->people->person())));
        $this->assertNull($tasks->find($second->publicId()), 'The membership\'s end takes them off.');
    }

    public function test_while_it_waits_the_schedule_bills_nothing_and_after_the_start_the_term_falls_due_a_term_on_on_the_billing_day_begun_then(): void
    {
        $from = $this->billingToday();
        [$program] = $this->orientation();
        $payer = $this->payer();
        $membership = $this->waitingFirstTerm($payer, $this->planAfter($program), $from);
        $dues = $this->app->make(MembershipDueItems::class);

        foreach ([1, 31, 59] as $day) {
            $on = MembershipDetails::addDays($from, $day);
            $this->onDay($on);
            $this->assertNotContains($payer->public_id, $dues->listPayersDue($on, MembershipBiller::Here), "Nothing falls due on day {$day}.");
            $run = $this->bill($payer, $on);
            $this->assertInstanceOf(Refusal::class, $run);
            $this->assertSame(RefusalCode::NothingOwed, $run->code);
        }
        $this->assertNull($dues->nextRenewalOf($membership), 'No renewal is coming, so no renewal notice, no card notice and no notice of a missing method is sent for it.');
        $this->assertNull($dues->nextChargedOf($membership));
        $this->assertSame([], $this->renewals($payer));

        $startsOn = MembershipDetails::addDays($from, 59);
        $this->assertTrue($this->startOnly($membership, $startsOn));
        $due = CarbonImmutable::parse($startsOn)->addMonthNoOverflow()->format('Y-m-d');
        $this->assertSame($due, $dues->nextRenewalOf($membership));
        $this->assertSame($startsOn, $this->app->make(BillingDays::class)->forMembership($membership)?->countedFrom);
        $this->onDay($due);
        $this->assertInstanceOf(BillingRun::class, $this->bill($payer, $due));
        $renewal = $this->stored(InvoiceLine::class)->where('for_record', $membership->public_id)->where('type', InvoiceLineType::MembershipTerm->value)->where('term_starts_on', $due)->sole();
        $this->assertNotNull($renewal->term_ends_on);
    }

    public function test_a_yearly_plan_started_on_a_31st_is_paid_through_the_30th_a_year_on(): void
    {
        $from = $this->billingToday();
        [$program] = $this->orientation();
        $payer = $this->payer();
        $membership = $this->waitingFirstTerm($payer, $this->planAfter($program, PlanTerm::Yearly), $from);
        $thirtyFirst = self::next31st($from);
        $this->onDay($thirtyFirst);

        $this->assertTrue($this->startOnly($membership, $thirtyFirst));

        $this->assertSame(CarbonImmutable::parse($thirtyFirst)->addYearNoOverflow()->subDay()->format('Y-m-d'), $this->app->make(MembershipStatuses::class)->getDetailsByMembership([$membership])[$membership->id]->paidThrough());
        $this->assertSame($thirtyFirst, $this->app->make(BillingDays::class)->forMembership($membership)?->countedFrom);
    }

    public function test_an_admins_assignment_to_be_paid_is_invoiced_with_no_last_day_and_waits_from_the_assignment_day(): void
    {
        $from = $this->billingToday();
        [$program] = $this->orientation();
        $holder = $this->payer();
        $membership = $this->app->make(MembershipRepository::class)->assignToPay($holder, $this->planAfter($program), ActedBy::person($this->people->person()));
        $this->assertInstanceOf(Membership::class, $membership);
        $invoice = $this->stored(Invoice::class)->where('origin_key', FirstTermInvoices::ORIGIN_KEY_PREFIX.$membership->public_id)->sole();
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->sole();
        $this->assertSame([$from, null], [$line->term_starts_on, $line->term_ends_on]);

        $this->onDay(MembershipDetails::addDays($from, 3));
        $this->ledgerRows->pay($invoice);

        $span = $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->sole();
        $this->assertSame([$from, null], [$span->starts_on, $span->paid_through], 'Paid, its span has no end.');
        $waiting = $this->app->make(FirstTerms::class)->waitingOf([$membership])[$membership->id] ?? null;
        $this->assertSame(MembershipDetails::addDays($from, 60), $waiting?->startsBy, 'The limit counts from the assignment day.');
    }

    public function test_a_cancel_during_the_wait_ends_the_membership_at_once_and_refunds_the_first_term_whole_to_the_method_that_paid(): void
    {
        $from = $this->billingToday();
        [$program] = $this->orientation();
        $payer = $this->payer();
        [$membership, $payment, $line] = $this->chargedWaitingFirstTerm($payer, $this->planAfter($program), $from);
        $today = MembershipDetails::addDays($from, 12);
        $this->onDay($today);
        [, $own] = $this->signedIn(person: $payer);
        $path = '/api/v1/memberships/'.$membership->public_id.'/cancel';

        $this->callOperationFromRead('POST', $path, null, $own)->assertStatus(200)
            ->assertJsonPath('endsOn', MembershipDetails::addDays($today, -1))->assertJsonPath('status', 'ended')->assertJsonPath('paidThrough', null)
            ->assertJsonPath('givenBack.amount', 2500)->assertJsonPath('heldAsCredit.amount', 0);
        $this->assertCount(1, $this->announced(HookName::MembershipCanceled, $membership->public_id), 'A cancel is announced (MEM-9).');
        $this->assertSame(1, DB::table('jobs')->where('payload', 'like', '%'.MembershipNotices::CANCELED_BEFORE_START.'%')->where('payload', 'like', '%'.$membership->public_id.'%')->count(), 'Every adult on the plan is told, once.');
        $this->callOperationFromRead('POST', $path, null, $own)->assertStatus(200)->assertJsonPath('endsOn', MembershipDetails::addDays($today, -1));
        $this->work();

        $order = $this->stored(RefundOrder::class)->where('payment_id', $payment->id)->sole();
        $this->assertSame([2500, $payer->id], [$order->amount, $order->ordered_by_person_id], 'Once, whole, in the payer\'s name, though the cancel was sent twice.');
        $this->assertSame(0, $this->stored(Credit::class)->where('given_back_of_line_id', $line->id)->count(), 'Nothing is kept as credit where the money can go back.');
        $this->assertSame(0, $this->corrections($membership), 'The term never starts.');
        $this->assertSame(0, $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->count());
        $this->assertSame([], $this->announced(HookName::MembershipFirstTermStarted, $membership->public_id));
        $this->assertSame([], $this->announced(HookName::MembershipStarted, $membership->public_id));
        $this->assertCount(1, $this->announced(HookName::MembershipCanceled, $membership->public_id), 'The second press tells nobody again.');
        $this->assertSame(MembershipStatus::Ended, $this->app->make(MembershipStatuses::class)->getMembershipStatusAt($this->stored(Membership::class)->whereKey($membership->id)->sole(), CarbonImmutable::now()->toDateTimeImmutable()));
        $this->onDay(MembershipDetails::addDays($from, 80));
        $this->runJob();
        $this->assertSame(0, $this->corrections($membership), 'The job starts nothing for it.');
    }

    public function test_a_cancel_during_the_wait_gives_back_as_credit_what_cannot_go_back_to_the_method_that_paid(): void
    {
        $from = $this->billingToday();
        [$program] = $this->orientation();
        $payer = $this->payer();
        $membership = $this->waitingFirstTerm($payer, $this->planAfter($program), $from);
        $line = $this->stored(InvoiceLine::class)->where('for_record', $membership->public_id)->sole();
        [, $own] = $this->signedIn(person: $payer);

        $this->callOperationFromRead('POST', '/api/v1/memberships/'.$membership->public_id.'/cancel', null, $own)->assertStatus(200)->assertJsonPath('status', 'ended')
            ->assertJsonPath('givenBack.amount', 0)->assertJsonPath('heldAsCredit.amount', 2500);

        $this->assertSame(0, $this->stored(RefundOrder::class)->whereIn('payment_id', $this->stored(Payment::class)->where('payer_person_id', $payer->id)->select('id'))->count());
        $this->assertSame([[$payer->id, 2500]], $this->stored(Credit::class)->where('given_back_of_line_id', $line->id)->get()->map(static fn (Credit $credit): array => [$credit->payer_person_id, $credit->amount])->all(), 'A payment no plugin here can refund goes back as credit, whole.');
    }

    public function test_a_cancel_during_the_wait_is_refused_while_the_charge_is_disputed_and_writes_nothing(): void
    {
        $from = $this->billingToday();
        [$program] = $this->orientation();
        $payer = $this->payer();
        [$membership, $payment] = $this->chargedWaitingFirstTerm($payer, $this->planAfter($program), $from);
        $this->disputeOf($payment);
        [, $own] = $this->signedIn(person: $payer);

        $this->callOperationFromRead('POST', '/api/v1/memberships/'.$membership->public_id.'/cancel', null, $own)->assertStatus(409)->assertJsonPath('error.code', 'paymentDisputed');

        $this->assertUntouched($membership, $payer);
    }

    public function test_a_cancel_during_the_wait_is_refused_as_unavailable_while_the_payment_company_cannot_be_reached(): void
    {
        $from = $this->billingToday();
        [$program] = $this->orientation();
        $payer = $this->payer();
        [$membership] = $this->chargedWaitingFirstTerm($payer, $this->planAfter($program), $from);
        $this->app->bind(FakePaymentGateway::class, static fn (): never => throw new \RuntimeException('The plugin could not be built.'));
        foreach ([PluginRegistry::class, RefundOrders::class, RefundWorker::class, FirstTermStarts::class] as $holder) {
            $this->app->forgetInstance($holder);
        }
        [, $own] = $this->signedIn(person: $payer);

        $refused = $this->callOperationFromRead('POST', '/api/v1/memberships/'.$membership->public_id.'/cancel', null, $own)->assertJsonPath('error.code', 'unavailable');

        $this->assertStringContainsString('Try again in a few minutes.', (string) $refused->json('error.message'));
        $this->assertUntouched($membership, $payer);
    }

    public function test_a_cancel_during_the_wait_of_a_term_paid_with_credit_gives_that_credit_back(): void
    {
        $from = $this->billingToday();
        [$program] = $this->orientation();
        $payer = $this->payer();
        $plan = $this->planAfter($program);
        $this->assertInstanceOf(Credit::class, DB::transaction(fn (): mixed => $this->ledger()->giveCredit($payer, new Money(2500, self::CURRENCY), 'A sample credit.')));
        $membership = $this->app->make(MembershipRepository::class)->create(new NewMembership($payer, $plan));
        $this->assertInstanceOf(Membership::class, $membership);
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Joining, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'First term', new Money(2500, self::CURRENCY), new LineTerm($from, null))),
        ], $from));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->assertSame(2500, DB::transaction(fn (): mixed => $this->ledger()->spendCredit($invoice)));
        $this->assertNotSame([], $this->app->make(FirstTerms::class)->waitingOf([$membership]), 'Paid with credit, it waits.');
        [, $own] = $this->signedIn(person: $payer);

        $this->callOperationFromRead('POST', '/api/v1/memberships/'.$membership->public_id.'/cancel', null, $own)->assertStatus(200)
            ->assertJsonPath('heldAsCredit.amount', 2500)->assertJsonPath('givenBack.amount', 0);

        $back = $this->stored(Credit::class)->where('given_back_of_line_id', $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->sole()->id)->sole();
        $this->assertSame([$payer->id, null, 2500], [$back->payer_person_id, $back->from_payment_id, $back->amount]);
    }

    public function test_a_limit_set_after_a_long_wait_starts_the_term_the_day_the_job_finds_it_due_and_the_days_it_waited_read_pending_after(): void
    {
        $this->settings->set(MembershipSettings::FIRST_TERM_STARTS_WITHIN_DAYS, 0);
        $from = $this->billingToday();
        [$program] = $this->orientation();
        $payer = $this->payer();
        $membership = $this->waitingFirstTerm($payer, $this->planAfter($program), $from);
        $today = MembershipDetails::addDays($from, 200);
        $this->onDay($today);
        $this->settings->set(MembershipSettings::FIRST_TERM_STARTS_WITHIN_DAYS, 60);
        $this->app->forgetInstance(FirstTerms::class);
        $this->app->forgetInstance(FirstTermStarts::class);

        $this->runJob();

        $this->assertSame([$today], $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->pluck('counted_from')->all(), 'Never earlier than the day the job found it due, so no term starts in the past.');
        $facts = $this->app->make(MembershipStatuses::class)->getDetailsByMembership([$this->stored(Membership::class)->whereKey($membership->id)->sole()])[$membership->id];
        $this->assertSame([MembershipStatus::Pending, MembershipStatus::Pending, MembershipStatus::Good], [$facts->getStatusOn(MembershipDetails::addDays($from, 1), false), $facts->getStatusOn(MembershipDetails::addDays($today, -1), false), $facts->getStatusOn($today, false)], 'The days it waited read pending afterwards too.');
        $this->assertSame($today, $facts->startedOn());
        $this->assertSame(MembershipStatus::Good, $this->app->make(MembershipStatuses::class)->getStatusNow($payer)->status);
    }

    public function test_with_no_limit_set_a_first_term_waits_for_the_program_alone(): void
    {
        $this->settings->set(MembershipSettings::FIRST_TERM_STARTS_WITHIN_DAYS, 0);
        $from = $this->billingToday();
        [$program, $certification] = $this->orientation();
        $payer = $this->payer();
        $membership = $this->waitingFirstTerm($payer, $this->planAfter($program), $from);
        $this->assertNull(($this->app->make(FirstTerms::class)->waitingOf([$membership])[$membership->id] ?? null)?->startsBy);
        [, $own] = $this->signedIn(person: $payer);
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $own)->assertStatus(200)
            ->assertJsonPath('firstTermStartsAfterProgram.id', $program->public_id)->assertJsonPath('firstTermStartsBy', null);
        $this->callOperation('GET', '/api/v1/organization')->assertStatus(200)->assertJsonPath('firstTermStartsWithinDays', null);

        $this->onDay(MembershipDetails::addDays($from, 400));
        $this->runJob();
        $this->assertSame(0, $this->corrections($membership), 'No limit runs out.');
        $this->assertNull($this->app->make(MembersWithoutAccessYet::class)->find($payer->publicId()), 'No task.');
        $this->assertSame(MembershipStatus::Pending, $this->app->make(MembershipStatuses::class)->getStatusNow($payer)->status);

        $this->listen($this->grant($payer, $certification));
        $this->assertSame([PeriodSource::ProgramCompleted], $this->stored(MembershipPeriodCorrection::class)->whereIn('membership_period_id', $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->select('id'))->pluck('recorded_by')->all());
    }

    public function test_a_change_of_plan_and_a_place_on_another_payers_plan_are_refused_while_it_waits_and_write_nothing(): void
    {
        $from = $this->billingToday();
        [$program] = $this->orientation();
        $person = $this->people->withSignIn();
        $this->savedFake($person, $this->plugin);
        $membership = $this->waitingFirstTerm($person, $this->planAfter($program), $from);
        $bigger = $this->planOf(PlanTerm::Yearly, 25000);
        [, $own] = $this->signedIn(person: $person);
        $path = '/api/v1/memberships/'.$membership->public_id;

        $this->callOperationFromRead('POST', $path.'/planChanges/preview', ['planId' => $bigger->public_id], $own)->assertStatus(409)
            ->assertJsonPath('error.code', 'termNotStarted')->assertJsonPath('error.message', 'Your plan can change once your first term has started.');
        $this->callOperationFromRead('POST', $path.'/planChanges', ['planId' => $bigger->public_id, 'effectiveOn' => $from, 'expectedTotal' => ['amount' => 0, 'currency' => self::CURRENCY]], [...$own, 'Idempotency-Key' => 'change-'.$this->ids->next()->value])
            ->assertStatus(409)->assertJsonPath('error.code', 'termNotStarted');
        $this->accept($this->invited($person), null)->assertStatus(409)->assertJsonPath('error.code', 'termNotStarted');

        $this->assertSame(0, $this->stored(MembershipPlanChange::class)->where('membership_id', $membership->id)->count());
        $this->assertNull($this->stored(Membership::class)->whereKey($membership->id)->sole()->ends_on);
    }

    public function test_a_start_writes_nothing_for_a_term_that_started_already_and_a_membership_the_import_source_bills_never_waits(): void
    {
        $from = $this->billingToday();
        [$program] = $this->orientation();
        $payer = $this->payer();
        $membership = $this->waitingFirstTerm($payer, $this->planAfter($program), $from);
        $starts = $this->app->make(FirstTermStarts::class);

        $this->assertTrue($this->startOnly($membership, $from));
        $this->assertFalse($this->startOnly($membership, $from), 'Started already, nothing is written.');
        $this->assertSame(1, $this->corrections($membership));
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->count());

        $this->assertFalse($this->actors->actingAs(FakeActorContext::job(StartFirstTerms::key()), fn (): bool|Refusal => $starts->start($this->paidMembership($this->payer(), $this->planOf(), $from, MembershipDetails::addDays($from, 30)), $from, MembershipWriter::LimitReached)), 'A membership whose first term had days never waits.');
    }

    public function test_a_first_term_that_waits_refunded_whole_with_the_day_moved_back_waits_for_nothing_and_is_never_started_or_billed(): void
    {
        $from = $this->billingToday();
        [$program] = $this->orientation();
        $payer = $this->payer();
        $membership = $this->app->make(MembershipRepository::class)->create(new NewMembership($payer, $this->planAfter($program)));
        $this->assertInstanceOf(Membership::class, $membership);
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Joining, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'First term', new Money(2500, self::CURRENCY), new LineTerm($from, null))),
        ], $from));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $charge = $this->payments->charge($invoice);
        $this->work();
        $payment = $this->stored(Payment::class)->where('reference', $charge->public_id)->sole();
        $this->assertNotSame([], $this->app->make(FirstTerms::class)->waitingOf([$membership]), 'Paid, it waits.');

        $admin = $this->people->person();
        $orders = $this->app->make(RefundOrders::class);
        $order = $orders->order($payment, new Money(2500, self::CURRENCY), null, 'Changed their mind.', ActedBy::person($admin), true);
        $this->assertInstanceOf(RefundOrder::class, $order);
        $this->assertInstanceOf(RefundOrder::class, $orders->confirm($order, ActedBy::person($admin)));
        $this->work();

        $this->assertGivenBackAndNeverStarted($membership, $payer, $from);
    }

    public function test_a_first_term_that_waits_voided_whole_waits_for_nothing_and_is_never_started_or_billed(): void
    {
        $from = $this->billingToday();
        [$program] = $this->orientation();
        $payer = $this->payer();
        $membership = $this->waitingFirstTerm($payer, $this->planAfter($program), $from);
        $invoice = $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->sole();
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->sole();

        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 2500, 'Charged by mistake.', ActedBy::system()));

        $this->assertGivenBackAndNeverStarted($membership, $payer, $from);
    }

    public function test_after_the_start_what_is_left_of_the_first_term_is_given_back_on_a_change_also_for_a_holder_who_completed_the_program_before_paying(): void
    {
        $from = $this->billingToday();
        [$program, $certification] = $this->orientation();
        $plan = $this->planAfter($program);
        $waited = $this->waitingFirstTerm($this->payer(), $plan, $from);
        $this->assertTrue($this->startOnly($waited, $from));
        $holder = $this->payer();
        $assigned = $this->app->make(MembershipRepository::class)->assignToPay($holder, $plan, ActedBy::person($this->people->person()));
        $this->assertInstanceOf(Membership::class, $assigned);
        $this->grant($holder, $certification);
        $invoice = $this->stored(Invoice::class)->where('origin_key', FirstTermInvoices::ORIGIN_KEY_PREFIX.$assigned->public_id)->sole();
        $this->ledgerRows->pay($invoice);
        $span = $this->stored(MembershipPeriod::class)->where('membership_id', $assigned->id)->sole();
        $this->assertNull($span->paid_through, 'Its span is recorded with no end, as its line has none.');
        $this->assertSame([PeriodSource::ProgramCompleted], $this->stored(MembershipPeriodCorrection::class)->where('membership_period_id', $span->id)->pluck('recorded_by')->all(), 'Started at once, the program completed before paying.');

        $today = MembershipDetails::addDays($from, 5);
        $this->onDay($today);

        foreach ([$waited, $assigned] as $membership) {
            $unused = $this->app->make(PresentTerms::class)->unused($membership, $today);
            $this->assertInstanceOf(UnusedPart::class, $unused, 'The open line is the present term once started.');
            $this->assertGreaterThan(0, $unused->amount->amount);
            $this->assertLessThan(2500, $unused->amount->amount);
        }
    }

    public function test_a_membership_ended_while_its_first_term_waits_never_starts_it(): void
    {
        $from = $this->billingToday();
        [$program, $certification] = $this->orientation();
        $payer = $this->payer();
        $membership = $this->waitingFirstTerm($payer, $this->planAfter($program), $from);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(MembershipRepository::class)->end($membership, null, 'Moved away.', ActedBy::person($this->people->person())));

        $this->onDay(MembershipDetails::addDays($from, 70));
        $this->runJob();
        $this->listen($this->grant($payer, $certification));

        $this->assertSame(0, $this->corrections($membership));
        $this->assertSame(0, $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->count());
        $this->assertSame([], $this->announced(HookName::MembershipFirstTermStarted, $membership->public_id));
        $this->assertSame([], $this->app->make(FirstTerms::class)->waitingOf([$this->stored(Membership::class)->whereKey($membership->id)->sole()]), 'Its read gives no day it starts by.');
    }

    /**
     * That a first term given back whole waits for nothing: its span no longer covers, no list of waiting terms
     * holds it, a run of the job past the limit writes nothing, and nothing falls due for it.
     *
     * @param  Membership  $membership  The membership.
     * @param  Person  $payer  Its payer.
     * @param  string  $from  Its first day of cover.
     */
    private function assertGivenBackAndNeverStarted(Membership $membership, Person $payer, string $from): void
    {
        $this->assertNotSame(MembershipStatus::Good, $this->app->make(MembershipStatuses::class)->getMembershipStatusAt($membership, CarbonImmutable::now()->toDateTimeImmutable()), 'Its cover is taken off.');
        $this->assertSame([], $this->app->make(FirstTerms::class)->waitingOf([$membership]));
        $this->assertNotContains($membership->id, array_map(static fn (array $pair): int => $pair[0]->id, $this->app->make(FirstTerms::class)->allWaiting()));
        $after = MembershipDetails::addDays($from, 75);
        $this->onDay($after);
        $this->runJob();
        $this->assertSame(0, $this->corrections($membership));
        $this->assertSame(0, $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->count());
        $this->assertNotContains($payer->public_id, $this->app->make(MembershipDueItems::class)->listPayersDue($after, MembershipBiller::Here));
    }

    /**
     * A program that grants a certification of its own, as the orientation does.
     *
     * @return array{0: Program, 1: Certification}
     */
    private function orientation(): array
    {
        $program = $this->app->make(ProgramFixture::class)->forMembers(stem: 'Sample orientation');
        $certification = $this->app->make(Certifications::class)->create(new CertificationDetails('Sample orientation '.$this->ids->next()->value, '', null, null, 30, 30, [], $program, null));
        $this->assertInstanceOf(Certification::class, $certification);

        return [$program, $certification];
    }

    /**
     * A plan whose first term starts after a program.
     *
     * @param  Program  $program  The program.
     * @param  PlanTerm  $term  Its term.
     * @param  int  $people  How many people it covers.
     */
    private function planAfter(Program $program, PlanTerm $term = PlanTerm::Monthly, int $people = 1): Plan
    {
        $plan = $this->app->make(PlanService::class)->create(new NewPlan(
            name: 'Sample Plan '.$this->ids->next()->value,
            price: new Money(2500, self::CURRENCY),
            term: $term,
            peopleCovered: $people,
            gracePeriodSeconds: 7 * Plan::SECONDS_A_DAY,
            needsApproval: false,
            publicCanBuy: true,
            firstTermProgramId: $program->public_id,
        ));
        $this->assertInstanceOf(Plan::class, $plan);

        return $plan;
    }

    /**
     * A membership whose first term waits: opened and its first term paid with no last day, as a join pays it.
     *
     * @param  Person  $payer  Who holds it and pays.
     * @param  Plan  $plan  The plan, which names a program.
     * @param  string  $from  The first day of cover, `Y-m-d`.
     * @param  ?Household  $household  The household it covers, for a family plan.
     */
    private function waitingFirstTerm(Person $payer, Plan $plan, string $from, ?Household $household = null): Membership
    {
        $membership = $this->app->make(MembershipRepository::class)->create(new NewMembership($payer, $plan, household: $household));
        $this->assertInstanceOf(Membership::class, $membership);
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Joining, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'First term', new Money($plan->price_amount, self::CURRENCY), new LineTerm($from, null))),
        ], $from));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->ledgerRows->pay($invoice);

        return $membership;
    }

    /**
     * That a refused cancel wrote nothing: the membership not ended or canceled, no refund ordered, no credit given.
     *
     * @param  Membership  $membership  The membership.
     * @param  Person  $payer  Its payer.
     */
    private function assertUntouched(Membership $membership, Person $payer): void
    {
        $stored = $this->stored(Membership::class)->whereKey($membership->id)->sole();
        $this->assertSame([null, null], [$stored->ends_on, $stored->canceled_at], 'Nothing is canceled.');
        $this->assertSame(0, $this->stored(Credit::class)->where('payer_person_id', $payer->id)->count(), 'No credit.');
        $this->assertSame(0, $this->stored(RefundOrder::class)->where('person_id', $payer->id)->count(), 'No order.');
    }

    /**
     * Record a dispute of the charge that took a payment opened, as its payment company reports it.
     *
     * @param  Payment  $payment  The payment.
     */
    private function disputeOf(Payment $payment): void
    {
        $reference = (string) $this->stored(Charge::class)->where('public_id', $payment->reference)->sole()->provider_reference;
        DB::transaction(function () use ($reference): void {
            $this->app->make(PaymentReports::class)->record($this->plugin, new PaymentReport(PaymentReportType::Dispute, str_replace('fake-ch-', 'fake-dp-', $reference), new \DateTimeImmutable('-1 hour'), chargeProviderReference: $reference, amount: new Money(2500, self::CURRENCY), disputeStatus: PaymentDisputeState::Opened));
        });
    }

    /**
     * A membership whose first term waits, paid by a charge through the fake plugin, so its money can go back to
     * the method that paid.
     *
     * @param  Person  $payer  Who holds it and pays.
     * @param  Plan  $plan  The plan, which names a program.
     * @param  string  $from  The first day of cover, `Y-m-d`.
     * @return array{0: Membership, 1: Payment, 2: InvoiceLine}
     */
    private function chargedWaitingFirstTerm(Person $payer, Plan $plan, string $from): array
    {
        $membership = $this->app->make(MembershipRepository::class)->create(new NewMembership($payer, $plan));
        $this->assertInstanceOf(Membership::class, $membership);
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Joining, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'First term', new Money($plan->price_amount, self::CURRENCY), new LineTerm($from, null))),
        ], $from));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $charge = $this->payments->charge($invoice);
        $this->work();
        $this->assertNotSame([], $this->app->make(FirstTerms::class)->waitingOf([$membership]), 'Paid, it waits.');

        return [$membership, $this->stored(Payment::class)->where('reference', $charge->public_id)->sole(), $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->sole()];
    }

    /**
     * Grant a person a certification by hand, as the system, and answer the hook it announced.
     *
     * @param  Person  $person  The person.
     * @param  Certification  $certification  The certification.
     */
    private function grant(Person $person, Certification $certification): HookAnnouncement
    {
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(CertificationHoldings::class)->grant($person, $certification, GrantMethod::Hand, ActedBy::system(), null));
        foreach (array_reverse($this->hooks->announced) as [$name, $facts]) {
            if ($name === HookName::CertificationGranted && ($facts['personId'] ?? null) === $person->public_id) {
                return $this->hookOf($name, $facts);
            }
        }
        $this->fail('The grant announced no hook.');
    }

    /**
     * A hook as a listener is handed it, happening now.
     *
     * @param  HookName  $name  Its name.
     * @param  array<string, string|int|bool|null>  $facts  What was announced.
     */
    private function hookOf(HookName $name, array $facts): HookAnnouncement
    {
        ['ids' => $ids, 'details' => $plain] = HookAnnouncement::split($facts);

        return new HookAnnouncement($this->ids->next(), $name, HookAnnouncement::VERSION, CarbonImmutable::now()->toDateTimeImmutable(), $ids, [], $plain, null, null, null);
    }

    /**
     * Run the listener of `certification.granted` on a hook, in a worker as the system.
     *
     * @param  HookAnnouncement  $hook  The hook.
     */
    private function listen(HookAnnouncement $hook): void
    {
        $this->actors->actingAs(FakeActorContext::job('hook:certification.granted'), function () use ($hook): bool {
            $this->app->make(StartFirstTermOnProgramCompleted::class)->handle($hook);

            return true;
        });
    }

    /**
     * Run the daily job, as the scheduler does.
     */
    private function runJob(): void
    {
        $this->actors->actingAs(FakeActorContext::job(StartFirstTerms::key()), function (): bool {
            $this->app->call([new StartFirstTerms, 'handle']);

            return true;
        });
    }

    /**
     * Start one membership's first term as the limit does, as the system.
     *
     * @param  Membership  $membership  The membership.
     * @param  string  $day  The day.
     * @return bool Whether it started.
     */
    private function startOnly(Membership $membership, string $day): bool
    {
        $started = $this->actors->actingAs(FakeActorContext::job(StartFirstTerms::key()), fn (): bool|Refusal => $this->app->make(FirstTermStarts::class)->start($membership, $day, MembershipWriter::LimitReached));
        $this->assertIsBool($started);

        return $started;
    }

    /**
     * How many corrections a membership's spans have.
     *
     * @param  Membership  $membership  The membership.
     */
    private function corrections(Membership $membership): int
    {
        return $this->stored(MembershipPeriodCorrection::class)->whereIn('membership_period_id', $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->select('id'))->count();
    }
}
