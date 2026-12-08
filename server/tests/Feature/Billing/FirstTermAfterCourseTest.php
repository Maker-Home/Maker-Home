<?php

declare(strict_types=1);

namespace Tests\Feature\Billing;

use App\Contracts\HookAnnouncer;
use App\Contracts\Memberships\Memberships;
use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Ledger\LedgerAdjustmentType;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Memberships\MembershipBiller;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PeriodSource;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Memberships\Standing;
use App\Jobs\Memberships\StartFirstTerms;
use App\Listeners\Memberships\StartFirstTermOnCourseCompleted;
use App\Models\Billing\AccountBillingDay;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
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
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Billing\BillingDays;
use App\Services\Billing\FirstTermInvoices;
use App\Services\Billing\MembershipDueItems;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Memberships\FirstTermNotices;
use App\Services\Memberships\FirstTerms;
use App\Services\Memberships\FirstTermStarts;
use App\Services\Memberships\MembershipService;
use App\Services\Memberships\PlanService;
use App\Services\Memberships\PresentTerms;
use App\Services\PaymentReports\RefundOrders;
use App\Services\Tasks\Facts\MembersWithoutAccessYet;
use App\Support\ActedBy;
use App\Support\Billing\BillingRun;
use App\Support\Certifications\CertificationFacts;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\LineTerm;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\MembershipFacts;
use App\Support\Memberships\MembershipSettings;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\NewPlan;
use App\Support\Memberships\UnusedPart;
use App\Support\Refusal;
use App\Support\Tasks\TaskFact;
use Carbon\CarbonImmutable;
use Database\Fixtures\CourseFixture;
use Tests\Feature\Memberships\OwnMembershipToEnd;
use Tests\Support\FakeActorContext;

/**
 * A plan whose first term starts after a course (docs/design.md MEM-24, PAY-5, PAY-7, PAY-33, MEM-2, MEM-7,
 * MEM-9, MEM-11, QUE-3): its first term is paid with no last day, so the member stands good from the first day
 * of cover, is paid through no day, has no billing day and is billed nothing. The term starts once, on the day
 * the holder completes the course or on the day the limit runs out, whichever comes first, with the correction
 * of the span and the billing day written together and announced once; from then on it renews as any
 * membership does. A cancel during the wait starts the term that day; a change of plan and a place on another
 * payer's plan are refused until the start. A member started at the limit is a task until they complete the
 * course or the membership ends.
 */
final class FirstTermAfterCourseTest extends BillingTestCase
{
    use OwnMembershipToEnd;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        // Every part announces to the one recorder the memberships' base binds, and the memberships are read
        // afresh, so they use this test's announcer and settings.
        $this->app->instance(HookAnnouncer::class, $this->hooks);
        foreach ([MembershipService::class, Memberships::class, FirstTermInvoices::class, FirstTerms::class, FirstTermStarts::class, CertificationHoldings::class] as $kept) {
            $this->app->forgetInstance($kept);
        }
    }

    public function test_a_first_term_that_waits_is_good_paid_through_no_day_with_no_billing_day_and_its_read_names_the_course_and_the_latest_day(): void
    {
        $from = $this->billingToday();
        [$course] = $this->orientation();
        $payer = $this->payer();
        $membership = $this->waitingFirstTerm($payer, $this->planAfter($course), $from);

        $span = $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->sole();
        $this->assertSame([$from, null, PeriodSource::Payment], [$span->starts_on, $span->paid_through, $span->recorded_by]);
        $this->assertSame(Standing::Good, $this->app->make(MembershipStandings::class)->personNow($payer)->standing);
        $this->assertNull($this->app->make(BillingDays::class)->forMembership($membership), 'No billing day is begun.');
        [, $own] = $this->signedIn(person: $payer);
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $own)->assertStatus(200)
            ->assertJsonPath('standing', 'good')->assertJsonPath('startedOn', $from)->assertJsonPath('paidThrough', null)
            ->assertJsonPath('firstTermStartsAfterCourse.id', $course->public_id)->assertJsonPath('firstTermStartsAfterCourse.name', $course->name)
            ->assertJsonPath('firstTermStartsBy', MembershipFacts::addDays($from, MembershipSettings::DEFAULT_FIRST_TERM_STARTS_WITHIN_DAYS));
    }

    public function test_completing_the_course_starts_the_term_on_the_day_of_the_grant_once_and_tells_the_payer(): void
    {
        $from = $this->billingToday();
        [$course, $certification] = $this->orientation();
        $payer = $this->payer();
        $plan = $this->planAfter($course);
        $membership = $this->waitingFirstTerm($payer, $plan, $from);
        $this->onDay(MembershipFacts::addDays($from, 9));
        $grantedOn = MembershipFacts::addDays($from, 9);
        $hook = $this->grant($payer, $certification);
        // The worker runs the listener the next day; the term starts on the grant's day.
        $this->onDay(MembershipFacts::addDays($from, 10));

        $this->listen($hook);
        $this->listen($hook);

        $paidThrough = MembershipFacts::addDays(CarbonImmutable::parse($grantedOn)->addMonthNoOverflow()->format('Y-m-d'), -1);
        $correction = $this->stored(MembershipPeriodCorrection::class)->whereIn('membership_period_id', $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->select('id'))->sole();
        $this->assertSame([$paidThrough, PeriodSource::CourseCompleted], [$correction->paid_through, $correction->recorded_by]);
        $this->assertSame([$grantedOn], $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->pluck('counted_from')->all(), 'One billing day, from the start.');
        $this->assertSame($paidThrough, $this->app->make(MembershipStandings::class)->factsOf([$membership])[$membership->id]->paidThrough());
        $started = $this->announced(HookName::MembershipFirstTermStarted, $membership->public_id);
        $this->assertCount(1, $started, 'Announced once.');
        $this->assertSame(['startsOn' => $grantedOn, 'paidThrough' => $paidThrough, 'startedBy' => 'courseCompleted'], array_intersect_key($started[0], array_flip(['startsOn', 'paidThrough', 'startedBy'])));

        $targets = $this->app->make(FirstTermNotices::class)->targets(FirstTermNotices::entries()[0], $this->hookOf(HookName::MembershipFirstTermStarted, $started[0]));
        $this->assertNotSame([], $targets);
        $this->assertSame($payer->id, $targets[0]->recipient->person?->id, 'The payer is told.');
        $this->assertSame(['term' => 'month', 'startsOn' => $grantedOn, 'paidThrough' => $paidThrough, 'nextDueOn' => MembershipFacts::addDays($paidThrough, 1)], array_intersect_key($targets[0]->parameters, array_flip(['term', 'startsOn', 'paidThrough', 'nextDueOn'])));
        [, $own] = $this->signedIn(person: $payer);
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $own)->assertStatus(200)
            ->assertJsonPath('paidThrough', $paidThrough)->assertJsonPath('firstTermStartsAfterCourse', null)->assertJsonPath('firstTermStartsBy', null);
    }

    public function test_on_a_households_plan_the_holders_completion_starts_the_term_and_another_adults_does_not(): void
    {
        $from = $this->billingToday();
        [$course, $certification] = $this->orientation();
        ['household' => $household, 'payer' => $holder, 'adult' => $adult] = $this->people->household();
        $plan = $this->planAfter($course, people: 4);
        $membership = $this->waitingFirstTerm($holder, $plan, $from, $household);

        $this->listen($this->grant($adult, $certification));
        $this->assertSame(0, $this->corrections($membership), 'Another adult\'s completion starts nothing.');

        $this->listen($this->grant($holder, $certification));
        $this->assertSame(1, $this->corrections($membership));
    }

    public function test_the_limit_starts_the_term_on_its_day_whether_the_job_runs_then_or_later_and_the_member_is_a_task_until_they_complete_the_course(): void
    {
        $from = $this->billingToday();
        [$course, $certification] = $this->orientation();
        $plan = $this->planAfter($course);
        $first = $this->payer();
        $second = $this->payer();
        // The late one's limit runs out three days before the day the job first runs after it.
        $late = $this->waitingFirstTerm($second, $plan, $from);
        $this->onDay(MembershipFacts::addDays($from, 3));
        $onTime = $this->waitingFirstTerm($first, $plan, MembershipFacts::addDays($from, 3));
        $lateDay = MembershipFacts::addDays($from, MembershipSettings::DEFAULT_FIRST_TERM_STARTS_WITHIN_DAYS);
        $limitDay = MembershipFacts::addDays($lateDay, 3);

        $this->onDay(MembershipFacts::addDays($limitDay, -1));
        $this->assertSame(0, $this->corrections($onTime));
        $this->onDay($limitDay);
        $this->runJob();
        $this->runJob();

        foreach ([[$onTime, $limitDay], [$late, $lateDay]] as [$membership, $day]) {
            $paidThrough = MembershipFacts::addDays(CarbonImmutable::parse($day)->addMonthNoOverflow()->format('Y-m-d'), -1);
            $correction = $this->stored(MembershipPeriodCorrection::class)->whereIn('membership_period_id', $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->select('id'))->sole();
            $this->assertSame([$paidThrough, PeriodSource::LimitReached], [$correction->paid_through, $correction->recorded_by], 'On the limit\'s day, whenever the job ran.');
            $this->assertSame([$day], $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->pluck('counted_from')->all());
        }
        $tasks = $this->app->make(MembersWithoutAccessYet::class);
        $this->assertEqualsCanonicalizing([$first->public_id, $second->public_id], array_values(array_intersect([$first->public_id, $second->public_id], array_map(static fn (TaskFact $task): string => $task->recordId->value, $tasks->items()))));
        $task = $tasks->find($first->publicId());
        $this->assertInstanceOf(TaskFact::class, $task);
        $this->assertSame([$onTime->public_id, $plan->public_id, $course->public_id], [$task->firstTerm?->membershipId->value, $task->firstTerm?->plan->id->value, $task->firstTerm?->course->id->value]);

        $this->grant($first, $certification);
        $this->assertNull($tasks->find($first->publicId()), 'Completing the course takes them off.');
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Memberships::class)->end($late, null, 'Moved away.', ActedBy::person($this->people->person())));
        $this->assertNull($tasks->find($second->publicId()), 'The membership\'s end takes them off.');
    }

    public function test_while_it_waits_the_schedule_bills_nothing_and_after_the_start_the_term_falls_due_a_term_on_on_the_billing_day_begun_then(): void
    {
        $from = $this->billingToday();
        [$course] = $this->orientation();
        $payer = $this->payer();
        $membership = $this->waitingFirstTerm($payer, $this->planAfter($course), $from);
        $dues = $this->app->make(MembershipDueItems::class);

        foreach ([1, 31, 59] as $day) {
            $on = MembershipFacts::addDays($from, $day);
            $this->onDay($on);
            $this->assertNotContains($payer->public_id, $dues->payersDue($on, MembershipBiller::Here), "Nothing falls due on day {$day}.");
            $run = $this->bill($payer, $on);
            $this->assertInstanceOf(Refusal::class, $run);
            $this->assertSame(RefusalCode::NothingOwed, $run->code);
        }
        $this->assertNull($dues->nextRenewalOf($membership), 'No renewal is coming, so no renewal notice, no card notice and no notice of a missing method is sent for it.');
        $this->assertNull($dues->nextChargedOf($membership));
        $this->assertSame([], $this->renewals($payer));

        $startsOn = MembershipFacts::addDays($from, 59);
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
        [$course] = $this->orientation();
        $payer = $this->payer();
        $membership = $this->waitingFirstTerm($payer, $this->planAfter($course, PlanTerm::Yearly), $from);
        $thirtyFirst = self::next31st($from);
        $this->onDay($thirtyFirst);

        $this->assertTrue($this->startOnly($membership, $thirtyFirst));

        $this->assertSame(CarbonImmutable::parse($thirtyFirst)->addYearNoOverflow()->subDay()->format('Y-m-d'), $this->app->make(MembershipStandings::class)->factsOf([$membership])[$membership->id]->paidThrough());
        $this->assertSame($thirtyFirst, $this->app->make(BillingDays::class)->forMembership($membership)?->countedFrom);
    }

    public function test_an_admins_assignment_to_be_paid_is_invoiced_with_no_last_day_and_waits_from_the_assignment_day(): void
    {
        $from = $this->billingToday();
        [$course] = $this->orientation();
        $holder = $this->payer();
        $membership = $this->app->make(Memberships::class)->assignToPay($holder, $this->planAfter($course), ActedBy::person($this->people->person()));
        $this->assertInstanceOf(Membership::class, $membership);
        $invoice = $this->stored(Invoice::class)->where('origin_key', FirstTermInvoices::ORIGIN_KEY_PREFIX.$membership->public_id)->sole();
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->sole();
        $this->assertSame([$from, null], [$line->term_starts_on, $line->term_ends_on]);

        $this->onDay(MembershipFacts::addDays($from, 3));
        $this->ledgerRows->pay($invoice);

        $span = $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->sole();
        $this->assertSame([$from, null], [$span->starts_on, $span->paid_through], 'Paid, its span has no end.');
        $waiting = $this->app->make(FirstTerms::class)->waitingOf([$membership])[$membership->id] ?? null;
        $this->assertSame(MembershipFacts::addDays($from, 60), $waiting?->startsBy, 'The limit counts from the assignment day.');
    }

    public function test_a_cancel_during_the_wait_starts_the_term_that_day_and_the_membership_ends_a_term_on(): void
    {
        $from = $this->billingToday();
        [$course] = $this->orientation();
        $payer = $this->payer();
        $membership = $this->waitingFirstTerm($payer, $this->planAfter($course), $from);
        $today = MembershipFacts::addDays($from, 12);
        $this->onDay($today);
        [, $own] = $this->signedIn(person: $payer);

        $ends = MembershipFacts::addDays(CarbonImmutable::parse($today)->addMonthNoOverflow()->format('Y-m-d'), -1);
        $this->callOperationFromRead('POST', '/api/v1/memberships/'.$membership->public_id.'/cancel', null, $own)->assertStatus(200)
            ->assertJsonPath('endsOn', $ends)->assertJsonPath('paidThrough', $ends)->assertJsonPath('firstTermStartsBy', null);

        $correction = $this->stored(MembershipPeriodCorrection::class)->whereIn('membership_period_id', $this->stored(MembershipPeriod::class)->where('membership_id', $membership->id)->select('id'))->sole();
        $this->assertSame([$ends, PeriodSource::Payment], [$correction->paid_through, $correction->recorded_by]);
        $this->assertSame([], $this->announced(HookName::MembershipFirstTermStarted, $membership->public_id), 'The cancel tells by its own notice.');
    }

    public function test_a_change_of_plan_and_a_place_on_another_payers_plan_are_refused_while_it_waits_and_write_nothing(): void
    {
        $from = $this->billingToday();
        [$course] = $this->orientation();
        $person = $this->people->withSignIn();
        $this->savedFake($person, $this->plugin);
        $membership = $this->waitingFirstTerm($person, $this->planAfter($course), $from);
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
        [$course] = $this->orientation();
        $payer = $this->payer();
        $membership = $this->waitingFirstTerm($payer, $this->planAfter($course), $from);
        $starts = $this->app->make(FirstTermStarts::class);

        $this->assertTrue($this->startOnly($membership, $from));
        $this->assertFalse($this->startOnly($membership, $from), 'Started already, nothing is written.');
        $this->assertSame(1, $this->corrections($membership));
        $this->assertSame(1, $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->count());

        $this->assertFalse($this->actors->actingAs(FakeActorContext::job(StartFirstTerms::key()), fn (): bool|Refusal => $starts->start($this->paidMembership($this->payer(), $this->planOf(), $from, MembershipFacts::addDays($from, 30)), $from, MembershipWriter::LimitReached)), 'A membership whose first term had days never waits.');
    }

    public function test_a_first_term_that_waits_refunded_whole_with_the_day_moved_back_waits_for_nothing_and_is_never_started_or_billed(): void
    {
        $from = $this->billingToday();
        [$course] = $this->orientation();
        $payer = $this->payer();
        $membership = $this->app->make(Memberships::class)->open(new NewMembership($payer, $this->planAfter($course)));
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
        [$course] = $this->orientation();
        $payer = $this->payer();
        $membership = $this->waitingFirstTerm($payer, $this->planAfter($course), $from);
        $invoice = $this->stored(Invoice::class)->where('payer_person_id', $payer->id)->sole();
        $line = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->sole();

        $this->assertInstanceOf(InvoiceAdjustment::class, $this->ledger()->adjust($invoice, $line, LedgerAdjustmentType::Void, 2500, 'Charged by mistake.', ActedBy::system()));

        $this->assertGivenBackAndNeverStarted($membership, $payer, $from);
    }

    public function test_after_the_start_what_is_left_of_the_first_term_is_given_back_on_a_change_also_for_a_holder_who_completed_the_course_before_paying(): void
    {
        $from = $this->billingToday();
        [$course, $certification] = $this->orientation();
        $plan = $this->planAfter($course);
        $waited = $this->waitingFirstTerm($this->payer(), $plan, $from);
        $this->assertTrue($this->startOnly($waited, $from));
        $holder = $this->payer();
        $assigned = $this->app->make(Memberships::class)->assignToPay($holder, $plan, ActedBy::person($this->people->person()));
        $this->assertInstanceOf(Membership::class, $assigned);
        $this->grant($holder, $certification);
        $invoice = $this->stored(Invoice::class)->where('origin_key', FirstTermInvoices::ORIGIN_KEY_PREFIX.$assigned->public_id)->sole();
        $this->ledgerRows->pay($invoice);
        $span = $this->stored(MembershipPeriod::class)->where('membership_id', $assigned->id)->sole();
        $this->assertNull($span->paid_through, 'Its span is recorded with no end, as its line has none.');
        $this->assertSame([PeriodSource::CourseCompleted], $this->stored(MembershipPeriodCorrection::class)->where('membership_period_id', $span->id)->pluck('recorded_by')->all(), 'Started at once, the course completed before paying.');

        $today = MembershipFacts::addDays($from, 5);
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
        [$course, $certification] = $this->orientation();
        $payer = $this->payer();
        $membership = $this->waitingFirstTerm($payer, $this->planAfter($course), $from);
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(Memberships::class)->end($membership, null, 'Moved away.', ActedBy::person($this->people->person())));

        $this->onDay(MembershipFacts::addDays($from, 70));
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
        $this->assertNotSame(Standing::Good, $this->app->make(MembershipStandings::class)->membershipAt($membership, CarbonImmutable::now()->toDateTimeImmutable()), 'Its cover is taken off.');
        $this->assertSame([], $this->app->make(FirstTerms::class)->waitingOf([$membership]));
        $this->assertNotContains($membership->id, array_map(static fn (array $pair): int => $pair[0]->id, $this->app->make(FirstTerms::class)->allWaiting()));
        $after = MembershipFacts::addDays($from, 75);
        $this->onDay($after);
        $this->runJob();
        $this->assertSame(0, $this->corrections($membership));
        $this->assertSame(0, $this->stored(AccountBillingDay::class)->where('membership_id', $membership->id)->count());
        $this->assertNotContains($payer->public_id, $this->app->make(MembershipDueItems::class)->payersDue($after, MembershipBiller::Here));
    }

    /**
     * A course that grants a certification of its own, as the orientation does.
     *
     * @return array{0: Course, 1: Certification}
     */
    private function orientation(): array
    {
        $course = $this->app->make(CourseFixture::class)->forMembers(stem: 'Sample orientation');
        $certification = $this->app->make(Certifications::class)->create(new CertificationFacts('Sample orientation '.$this->ids->next()->value, '', null, null, 30, 30, [], $course, null, true));
        $this->assertInstanceOf(Certification::class, $certification);

        return [$course, $certification];
    }

    /**
     * A plan whose first term starts after a course.
     *
     * @param  Course  $course  The course.
     * @param  PlanTerm  $term  Its term.
     * @param  int  $people  How many people it covers.
     */
    private function planAfter(Course $course, PlanTerm $term = PlanTerm::Monthly, int $people = 1): Plan
    {
        $plan = $this->app->make(PlanService::class)->create(new NewPlan(
            name: 'Sample Plan '.$this->ids->next()->value,
            price: new Money(2500, self::CURRENCY),
            term: $term,
            peopleCovered: $people,
            gracePeriodSeconds: 7 * Plan::SECONDS_A_DAY,
            needsApproval: false,
            publicCanBuy: true,
            firstTermCourseId: $course->public_id,
        ));
        $this->assertInstanceOf(Plan::class, $plan);

        return $plan;
    }

    /**
     * A membership whose first term waits: opened and its first term paid with no last day, as a join pays it.
     *
     * @param  Person  $payer  Who holds it and pays.
     * @param  Plan  $plan  The plan, which names a course.
     * @param  string  $from  The first day of cover, `Y-m-d`.
     * @param  ?Household  $household  The household it covers, for a family plan.
     */
    private function waitingFirstTerm(Person $payer, Plan $plan, string $from, ?Household $household = null): Membership
    {
        $membership = $this->app->make(Memberships::class)->open(new NewMembership($payer, $plan, household: $household));
        $this->assertInstanceOf(Membership::class, $membership);
        $invoice = $this->ledger()->raise(new NewInvoice($payer, LedgerInvoiceType::Joining, [
            new PricedLine(new DueItem(InvoiceLineType::MembershipTerm, $membership->public_id, 'First term', new Money($plan->price_amount, self::CURRENCY), new LineTerm($from, null))),
        ], $from));
        $this->assertInstanceOf(Invoice::class, $invoice);
        $this->ledgerRows->pay($invoice);

        return $membership;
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
        ['ids' => $ids, 'facts' => $plain] = HookAnnouncement::split($facts);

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
            $this->app->make(StartFirstTermOnCourseCompleted::class)->handle($hook);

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
