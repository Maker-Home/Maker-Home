<?php

declare(strict_types=1);

namespace Tests\Feature\Joining;

use App\Contracts\Memberships\MembershipStandings;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\PlanTerm;
use App\Enums\Memberships\Standing;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\Purchases\PurchaseLine;
use App\Services\Billing\BillingDays;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Memberships\PlanService;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationFacts;
use App\Support\Memberships\MembershipFacts;
use App\Support\Memberships\MembershipSettings;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewPlan;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\CourseFixture;

/**
 * Joining a plan whose first term starts after a course (docs/design.md MEM-4, MEM-5, MEM-24, PAY-29): a
 * visitor who pays is a member in good standing at once, with a first term that has no last day on its line,
 * paid through no day and with no billing day, and the membership's read names the course and the day the term
 * starts at the latest; a member who comes back having completed the course starts the term that day, exactly
 * as any join does. A visitor reads the plan with its course.
 */
final class FirstTermAfterCourseJoinTest extends JoiningTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(CertificationHoldings::class);
    }

    public function test_a_visitor_who_pays_is_a_member_at_once_with_a_first_term_that_waits_for_the_course(): void
    {
        [$course] = $this->orientation();
        $plan = $this->planAfter($course);
        $body = $this->visitor();
        $this->callOperation('GET', '/api/v1/plans/'.$plan->public_id)->assertStatus(200)
            ->assertJsonPath('firstTermStartsAfterCourse.id', $course->public_id)->assertJsonPath('firstTermStartsAfterCourse.name', $course->name);
        [$purchaseId, $secret] = $this->joined($plan, $body);
        $line = $this->stored(PurchaseLine::class)->where('purchase_id', $this->purchase($purchaseId)->id)->sole();
        $this->assertSame([$this->fixture->day(0), null], [substr((string) $line->starts_on, 0, 10), $line->ends_on]);
        $this->signAll($purchaseId, $secret);
        $this->payFor($purchaseId, $secret);

        $person = $this->peopleAt($body['email'])[0];
        $membership = $this->stored(Membership::class)->where('person_id', $person->id)->sole();
        $this->assertSame(Standing::Good, $this->app->make(MembershipStandings::class)->personNow($person)->standing, 'A member from the day they pay.');
        $this->assertNull($this->app->make(BillingDays::class)->forMembership($membership), 'No billing day until the term starts.');
        $invoice = $this->stored(Invoice::class)->whereKey($this->purchase($purchaseId)->invoice_id)->sole();
        $invoiceLine = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->where('type', InvoiceLineType::MembershipTerm->value)->sole();
        $this->assertSame([$this->fixture->day(0), null], [$invoiceLine->term_starts_on, $invoiceLine->term_ends_on]);
        $this->assertSame("{$plan->name} membership, first month from completing {$course->name}", $invoiceLine->words, 'The receipt says when the term starts.');
        [, $own] = $this->signedIn(person: $person);
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $own)->assertStatus(200)
            ->assertJsonPath('standing', 'good')->assertJsonPath('paidThrough', null)
            ->assertJsonPath('firstTermStartsAfterCourse.id', $course->public_id)
            ->assertJsonPath('firstTermStartsBy', MembershipFacts::addDays($this->fixture->day(0), MembershipSettings::DEFAULT_FIRST_TERM_STARTS_WITHIN_DAYS));
    }

    public function test_a_member_who_comes_back_having_completed_the_course_starts_the_term_that_day_as_any_join_does(): void
    {
        [$course, $certification] = $this->orientation();
        $lapsed = $this->fixture->lapsed();
        $holder = $this->stored(Person::class)->whereKey($lapsed->person_id)->sole();
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(CertificationHoldings::class)->grant($holder, $certification, GrantMethod::Hand, ActedBy::system(), null));
        [, $headers] = $this->signedIn(person: $holder);
        [$purchaseId, $secret] = $this->joined($this->planAfter($course), [], $headers);
        $this->callOperation('POST', '/api/v1/people/'.$holder->public_id.'/agreementSignatures', ['documentId' => $this->agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => $holder->display_name], $headers)->assertStatus(201);
        $this->payFor($purchaseId, $secret);

        $again = $this->stored(Membership::class)->where('person_id', $holder->id)->whereKeyNot($lapsed->id)->sole();
        $line = $this->stored(InvoiceLine::class)->where('for_record', $again->public_id)->sole();
        $paidThrough = MembershipFacts::addDays(CarbonImmutable::parse($this->fixture->day(0))->addMonthNoOverflow()->format('Y-m-d'), -1);
        $this->assertSame([$this->fixture->day(0), $paidThrough], [$line->term_starts_on, $line->term_ends_on]);
        $this->assertSame($this->fixture->day(0), $this->app->make(BillingDays::class)->forMembership($again)?->countedFrom, 'Today is the billing day.');
        $this->callOperation('GET', '/api/v1/memberships/'.$again->public_id, headers: $headers)->assertStatus(200)
            ->assertJsonPath('paidThrough', $paidThrough)->assertJsonPath('firstTermStartsAfterCourse', null)->assertJsonPath('firstTermStartsBy', null);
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
     * A monthly plan joined online whose first term starts after a course.
     *
     * @param  Course  $course  The course.
     */
    private function planAfter(Course $course): Plan
    {
        $plan = $this->app->make(PlanService::class)->create(new NewPlan(
            name: 'Sample Plan '.$this->ids->next()->value,
            price: new Money(2500, 'USD'),
            term: PlanTerm::Monthly,
            peopleCovered: 1,
            gracePeriodSeconds: 7 * Plan::SECONDS_A_DAY,
            needsApproval: false,
            publicCanBuy: true,
            firstTermCourseId: $course->public_id,
        ));
        $this->assertInstanceOf(Plan::class, $plan);

        return $plan;
    }
}
