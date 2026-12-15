<?php

declare(strict_types=1);

namespace Tests\Feature\Joining;

use App\Contracts\Memberships\MembershipStatuses;
use App\Enums\Catalogue\HookName;
use App\Enums\Certifications\GrantMethod;
use App\Enums\Ledger\InvoiceLineType;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PlanTerm;
use App\Listeners\Joining\InviteToChatAtJoining;
use App\Models\Certifications\Certification;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Purchases\PurchaseLine;
use App\Services\Billing\BillingDays;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\Certifications;
use App\Services\Joining\JoiningNotices;
use App\Services\Memberships\FirstTermStarts;
use App\Services\Memberships\PlanService;
use App\Support\ActedBy;
use App\Support\Certifications\CertificationDetails;
use App\Support\Memberships\MembershipDetails;
use App\Support\Memberships\MembershipSettings;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewPlan;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Database\Fixtures\ProgramFixture;

/**
 * Joining a plan whose first term starts after a program (docs/design.md MEM-4, MEM-5, MEM-24, PAY-29): a
 * visitor who pays stands pending, a member for classes and events alone, with a first term that has no last day
 * on its line, paid through no day and with no billing day, and no start announced yet; the membership's read
 * names the program and the day the term starts at the latest; a member who comes back having completed the program starts the term that day, exactly
 * as any join does. A visitor reads the plan with its program.
 */
final class FirstTermAfterProgramJoinTest extends JoiningTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(CertificationHoldings::class);
    }

    public function test_a_visitor_who_pays_stands_pending_with_a_first_term_that_waits_for_the_program(): void
    {
        [$program] = $this->orientation();
        $plan = $this->planAfter($program);
        $body = $this->visitor();
        $this->callOperation('GET', '/api/v1/plans/'.$plan->public_id)->assertStatus(200)
            ->assertJsonPath('firstTermStartsAfterProgram.id', $program->public_id)->assertJsonPath('firstTermStartsAfterProgram.name', $program->name);
        [$purchaseId, $secret] = $this->joined($plan, $body);
        $line = $this->stored(PurchaseLine::class)->where('purchase_id', $this->purchase($purchaseId)->id)->sole();
        $this->assertSame([$this->fixture->day(0), null], [substr((string) $line->starts_on, 0, 10), $line->ends_on]);
        $this->signAll($purchaseId, $secret);
        $this->payFor($purchaseId, $secret);

        $person = $this->peopleAt($body['email'])[0];
        $membership = $this->stored(Membership::class)->where('person_id', $person->id)->sole();
        $status = $this->app->make(MembershipStatuses::class)->getStatusNow($person);
        $this->assertSame([MembershipStatus::Pending, true, true], [$status->status, $status->firstTermWaits, $status->isSessionMember()], 'Pending until the term starts, a member for events meanwhile.');
        $this->assertNotContains(HookName::MembershipStarted, array_map(static fn (array $hook): HookName => $hook[0], $this->hooks->announced), 'Its start is announced when the term starts.');
        $this->assertSame([$person->public_id], $this->joinedAnnounced(), 'Joined at payment, which sends the welcome and the invitation to chat.');
        $this->assertSame(HookName::MembershipJoined, JoiningNotices::entries()[0]->hook);
        $this->assertSame(HookName::MembershipJoined, InviteToChatAtJoining::HOOK);
        $this->assertNull($this->app->make(BillingDays::class)->forMembership($membership), 'No billing day until the term starts.');
        $invoice = $this->stored(Invoice::class)->whereKey($this->purchase($purchaseId)->invoice_id)->sole();
        $invoiceLine = $this->stored(InvoiceLine::class)->where('invoice_id', $invoice->id)->where('type', InvoiceLineType::MembershipTerm->value)->sole();
        $this->assertSame([$this->fixture->day(0), null], [$invoiceLine->term_starts_on, $invoiceLine->term_ends_on]);
        $this->assertSame("{$plan->name} membership, first month from completing {$program->name}", $invoiceLine->words, 'The receipt says when the term starts.');
        [, $own] = $this->signedIn(person: $person);
        $this->callOperation('GET', '/api/v1/memberships/'.$membership->public_id, headers: $own)->assertStatus(200)
            ->assertJsonPath('status', 'pending')->assertJsonPath('paidThrough', null)
            ->assertJsonPath('firstTermStartsAfterProgram.id', $program->public_id)
            ->assertJsonPath('firstTermStartsBy', MembershipDetails::addDays($this->fixture->day(0), MembershipSettings::DEFAULT_FIRST_TERM_STARTS_WITHIN_DAYS));

        $this->assertTrue($this->app->make(FirstTermStarts::class)->start($membership, $this->fixture->day(0), MembershipWriter::ProgramCompleted));
        $this->assertContains(HookName::MembershipStarted, array_map(static fn (array $hook): HookName => $hook[0], $this->hooks->announced), 'The start is announced when the term starts.');
        $this->assertSame([$person->public_id], $this->joinedAnnounced(), 'And the joining is not announced again.');
    }

    public function test_a_member_who_comes_back_having_completed_the_program_starts_the_term_that_day_as_any_join_does(): void
    {
        [$program, $certification] = $this->orientation();
        $lapsed = $this->fixture->lapsed();
        $holder = $this->stored(Person::class)->whereKey($lapsed->person_id)->sole();
        $this->assertNotInstanceOf(Refusal::class, $this->app->make(CertificationHoldings::class)->grant($holder, $certification, GrantMethod::Hand, ActedBy::system(), null));
        [, $headers] = $this->signedIn(person: $holder);
        [$purchaseId, $secret] = $this->joined($this->planAfter($program), [], $headers);
        $this->callOperation('POST', '/api/v1/people/'.$holder->public_id.'/agreementSignatures', ['documentId' => $this->agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => $holder->display_name], $headers)->assertStatus(201);
        $this->payFor($purchaseId, $secret);

        $again = $this->stored(Membership::class)->where('person_id', $holder->id)->whereKeyNot($lapsed->id)->sole();
        $line = $this->stored(InvoiceLine::class)->where('for_record', $again->public_id)->sole();
        $paidThrough = MembershipDetails::addDays(CarbonImmutable::parse($this->fixture->day(0))->addMonthNoOverflow()->format('Y-m-d'), -1);
        $this->assertSame([$this->fixture->day(0), $paidThrough], [$line->term_starts_on, $line->term_ends_on]);
        $this->assertSame($this->fixture->day(0), $this->app->make(BillingDays::class)->forMembership($again)?->countedFrom, 'Today is the billing day.');
        $this->callOperation('GET', '/api/v1/memberships/'.$again->public_id, headers: $headers)->assertStatus(200)
            ->assertJsonPath('paidThrough', $paidThrough)->assertJsonPath('firstTermStartsAfterProgram', null)->assertJsonPath('firstTermStartsBy', null);
    }

    /**
     * The people `membership.joined` was announced for, in order.
     *
     * @return list<mixed>
     */
    private function joinedAnnounced(): array
    {
        return array_values(array_map(static fn (array $hook): mixed => $hook[1]['personId'] ?? null, array_filter($this->hooks->announced, static fn (array $hook): bool => $hook[0] === HookName::MembershipJoined)));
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
     * A monthly plan joined online whose first term starts after a program.
     *
     * @param  Program  $program  The program.
     */
    private function planAfter(Program $program): Plan
    {
        $plan = $this->app->make(PlanService::class)->create(new NewPlan(
            name: 'Sample Plan '.$this->ids->next()->value,
            price: new Money(2500, 'USD'),
            term: PlanTerm::Monthly,
            peopleCovered: 1,
            gracePeriodSeconds: 7 * Plan::SECONDS_A_DAY,
            needsApproval: false,
            publicCanBuy: true,
            firstTermProgramId: $program->public_id,
        ));
        $this->assertInstanceOf(Plan::class, $plan);

        return $plan;
    }
}
