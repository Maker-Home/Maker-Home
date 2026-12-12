<?php

declare(strict_types=1);

namespace Tests\Feature\Joining;

use App\Contracts\Authorizer;
use App\Contracts\CallerIdentifier;
use App\Contracts\Memberships\MembershipRepository;
use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Permissions\RecordAuthorization;
use App\Contracts\Permissions\ScopeSubjectResolver;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Memberships\MembershipStatus;
use App\Enums\Memberships\MembershipWriter;
use App\Enums\Memberships\PlanTerm;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Services\Billing\BillingDays;
use App\Services\Memberships\PlanService;
use App\Services\Permissions\PermissionFunction;
use App\Support\Memberships\Money;
use App\Support\Memberships\NewMembership;
use App\Support\Memberships\NewPlan;
use App\Support\Refusal;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\Permissions\FixedScopeSubjectResolver;

/**
 * A person on record joins as themselves (docs/design.md MEM-4, PAY-29): signed in, or on a screen handed
 * over to them, with no input; one whose membership is pending, good or in grace does not join again,
 * and one whose membership lapsed or ended does. And the plans, one list and one read for every
 * audience (R581).
 */
final class JoinAsYourselfTest extends JoiningTestCase
{
    public function test_a_person_signed_in_joins_as_themselves_and_no_second_record_is_made(): void
    {
        [$person, $headers] = $this->signedIn();
        $plan = $this->fixture->plan();
        $peopleBefore = $this->stored(Person::class)->count();

        $this->join($plan, ['legalName' => 'Someone Else'], $headers)->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $started = $this->join($plan, [], $headers)->assertStatus(201)->assertJsonPath('purchase.agreements.0.documentId', $this->agreement->public_id)
            ->assertJsonPath('purchase.agreements.0.signed', false);
        $purchaseId = (string) $started->json('purchase.id');
        $secret = (string) $started->json('secret');
        $this->callOperation('POST', '/api/v1/people/'.$person->public_id.'/agreementSignatures', ['documentId' => $this->agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => $person->display_name], $headers)->assertStatus(201);
        $this->callOperation('GET', '/api/v1/purchases/'.$purchaseId.'?secret='.urlencode($secret))->assertJsonPath('agreements.0.signed', true);
        $this->payFor($purchaseId, $secret);

        $this->assertSame($peopleBefore, $this->stored(Person::class)->count(), 'No second record is made.');
        $membership = $this->stored(Membership::class)->where('person_id', $person->id)->sole();
        $this->assertSame($plan->id, $membership->plan_id);
        $this->assertSame(MembershipStatus::Good, $this->app->make(MembershipStatuses::class)->getStatusNow($person)->status);
        $this->join($this->fixture->plan(), [], $headers)->assertStatus(409)->assertJsonPath('error.code', 'alreadyMember')
            ->assertJsonPath('error.message', 'You already have a membership, so there is nothing to join.');
    }

    public function test_a_lapsed_or_ended_member_joins_again_once_with_today_as_the_billing_day_and_one_in_grace_does_not(): void
    {
        $grace = $this->fixture->inGrace();
        [, $graceHeaders] = $this->signedIn(person: $this->stored(Person::class)->whereKey($grace->person_id)->sole());
        $this->join($this->fixture->plan(), [], $graceHeaders)->assertStatus(409)->assertJsonPath('error.code', 'alreadyMember')
            ->assertJsonPath('error.message', 'You already have a membership, so there is nothing to join.');

        $lapsed = $this->fixture->lapsed();
        $lapsedBefore = $this->stored(Membership::class)->whereKey($lapsed->id)->sole()->getAttributes();
        $holder = $this->stored(Person::class)->whereKey($lapsed->person_id)->sole();
        $this->assertSame(MembershipStatus::Lapsed, $this->app->make(MembershipStatuses::class)->getStatusNow($holder)->status);
        [, $lapsedHeaders] = $this->signedIn(person: $holder);
        [$lapsedPurchaseId, $lapsedSecret] = $this->joined($this->fixture->plan(), [], $lapsedHeaders);
        $this->callOperation('POST', '/api/v1/people/'.$holder->public_id.'/agreementSignatures', ['documentId' => $this->agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => $holder->display_name], $lapsedHeaders)->assertStatus(201);
        $this->payFor($lapsedPurchaseId, $lapsedSecret);

        $again = $this->stored(Membership::class)->where('person_id', $holder->id)->whereKeyNot($lapsed->id)->sole();
        $this->assertSame($this->fixture->day(0), $this->app->make(BillingDays::class)->forMembership($again)?->countedFrom, 'Coming back after a lapse, today is the billing day.');
        $this->assertSame(MembershipStatus::Good, $this->app->make(MembershipStatuses::class)->getStatusNow($holder)->status);
        $this->assertSame($lapsedBefore, $this->stored(Membership::class)->whereKey($lapsed->id)->sole()->getAttributes(), 'The lapsed membership is left as it is.');
        $this->join($this->fixture->plan(), [], $lapsedHeaders)->assertStatus(409)->assertJsonPath('error.code', 'alreadyMember');

        $endedHolder = $this->people->withSignIn();
        $memberships = $this->app->make(MembershipRepository::class);
        $ended = $memberships->create(new NewMembership($endedHolder, $this->fixture->plan(), endsOn: $this->fixture->day(-5)));
        $this->assertInstanceOf(Membership::class, $ended);
        $this->assertNotInstanceOf(Refusal::class, $memberships->recordPeriod($ended, $this->fixture->day(-60), $this->fixture->day(-30), MembershipWriter::Payment));
        $this->assertSame(MembershipStatus::Ended, $this->app->make(MembershipStatuses::class)->getStatusNow($endedHolder)->status);
        [, $endedHeaders] = $this->signedIn(person: $endedHolder);
        [$purchaseId, $secret] = $this->joined($this->fixture->plan(), [], $endedHeaders);
        $this->callOperation('POST', '/api/v1/people/'.$endedHolder->public_id.'/agreementSignatures', ['documentId' => $this->agreement->public_id, 'versionNumber' => 1, 'nameAsSigned' => $endedHolder->display_name], $endedHeaders)->assertStatus(201);
        $this->payFor($purchaseId, $secret);

        $new = $this->stored(Membership::class)->where('person_id', $endedHolder->id)->whereKeyNot($ended->id)->sole();
        $this->assertSame($this->fixture->day(0), $this->app->make(BillingDays::class)->forMembership($new)?->countedFrom, 'Coming back after an end, today is the billing day.');
        $this->assertSame(MembershipStatus::Good, $this->app->make(MembershipStatuses::class)->getStatusNow($endedHolder)->status);
    }

    public function test_on_a_screen_handed_over_the_person_joins_as_themselves_and_the_admins_record_is_untouched(): void
    {
        $subjects = new FixedScopeSubjectResolver;
        $this->swap(ScopeSubjectResolver::class, $subjects);
        foreach ([PermissionFunction::class, Authorizer::class, RecordAuthorization::class] as $holdsSubjects) {
            $this->app->forgetInstance($holdsSubjects);
        }
        $identified = new ScriptedCallerIdentifier;
        $this->swap(CallerIdentifier::class, $identified);
        $admin = $this->people->withSignIn();
        $person = $this->people->person();
        $caller = $this->callers->caller($person, TokenScope::HandOver);
        $identified->accept('handedOver', $caller);
        $identified->accept('notIssued', $this->callers->caller($this->people->person(), TokenScope::HandOver));
        $subjects->issue($caller, $person);

        $this->join($this->fixture->plan(), [], ['Authorization' => 'Bearer notIssued'])->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing');
        [$purchaseId] = $this->joined($this->fixture->plan(), [], ['Authorization' => 'Bearer handedOver']);

        $purchase = $this->purchase($purchaseId);
        $this->assertSame($person->id, $purchase->buyer_person_id, 'The person handed the screen is the buyer.');
        $this->assertNotSame($admin->id, $purchase->buyer_person_id);
        $this->assertSame(0, $this->stored(Membership::class)->where('person_id', $admin->id)->count());
    }

    public function test_a_visitor_lists_and_reads_the_plans_joined_online_and_an_admin_every_plan(): void
    {
        $plans = $this->app->make(PlanService::class);
        $online = $this->fixture->plan();
        $notSold = $this->accepted($plans->create(new NewPlan(name: 'Sample Desk Plan', price: new Money(1000, 'USD'), term: PlanTerm::Monthly, peopleCovered: 1, gracePeriodSeconds: 0, needsApproval: false, publicCanBuy: false)));
        $approved = $this->accepted($plans->create(new NewPlan(name: 'Sample Approved Plan', price: new Money(1000, 'USD'), term: PlanTerm::Monthly, peopleCovered: 1, gracePeriodSeconds: 0, needsApproval: true, publicCanBuy: true)));
        [, $admin] = $this->signedIn([Permission::MembersPlanView]);

        $listed = $this->allPlanIds([]);
        $this->assertContains($online->public_id, $listed);
        $this->assertNotContains($notSold->public_id, $listed, 'A plan the public cannot buy is left out.');
        $this->assertNotContains($approved->public_id, $listed, 'A plan that needs approval is not sold online yet.');
        $everything = $this->allPlanIds($admin);
        $this->assertContains($notSold->public_id, $everything);
        $this->assertContains($approved->public_id, $everything);

        $this->callOperation('GET', '/api/v1/plans/'.$online->public_id)->assertStatus(200)->assertJsonPath('id', $online->public_id)->assertHeader('Cache-Control', 'no-store');
        $this->callOperation('GET', '/api/v1/plans/'.$notSold->public_id)->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.plan.view');
        $this->callOperation('GET', '/api/v1/plans/'.$notSold->public_id, headers: $admin)->assertStatus(200);
        $this->join($approved, $this->visitor())->assertStatus(403)->assertJsonPath('error.code', 'permissionMissing')->assertJsonPath('error.permission', 'members.plan.view');
        $this->join($notSold, [], $admin)->assertStatus(404);
    }

    /**
     * Every plan's id the list gives a caller, page by page.
     *
     * @param  array<string, string>  $headers  Who calls.
     * @return list<string>
     */
    private function allPlanIds(array $headers): array
    {
        $ids = [];
        $cursor = null;
        do {
            $page = $this->callOperation('GET', '/api/v1/plans?limit=200'.($cursor === null ? '' : '&cursor='.urlencode($cursor)), headers: $headers)->assertStatus(200);
            foreach ((array) $page->json('items') as $plan) {
                $this->assertIsArray($plan);
                $ids[] = (string) $plan['id'];
            }
            $cursor = $page->json('nextCursor');
        } while (is_string($cursor));

        return $ids;
    }

    /**
     * The plan made, or the test fails.
     *
     * @param  Plan|Refusal  $made  What making it answered.
     */
    private function accepted(Plan|Refusal $made): Plan
    {
        $this->assertInstanceOf(Plan::class, $made);

        return $made;
    }
}
