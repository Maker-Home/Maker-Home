<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;

/**
 * Plans listed, made and changed, and memberships listed, read and assigned (docs/design.md MEM-3,
 * MEM-6, MEM-11, MIG-25): what each sends the API and shows of its answers.
 */
final class MembershipsTest extends AdminTestCase
{
    private const string PLAN = 'PlanPlanPlanPlanPlan01';

    private const string MEMBERSHIP = 'MemberMemberMember0001';

    public function test_the_plans_are_listed_and_paged_and_offered_in_the_menu_to_who_may_see_them(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage);
        $this->api->answer('GET', '/api/v1/plans', 200, self::page([self::plan(self::PLAN, ['term' => 'yearly'])], 'plansNext'));

        $page = $this->get('/admin/plans')->assertOk();

        $page->assertSee('Sample plan')->assertSee('2500 USD')->assertSee('Yearly')->assertSee('New plan');
        $page->assertSee('href="http://localhost/admin/plans?cursor=plansNext"', false);
        $page->assertSee('<span class="nav-link-title">Plans</span>', false)->assertDontSee('<span class="nav-link-title">Memberships</span>', false);
        self::assertNothingInline($page);
    }

    public function test_a_new_plan_is_sent_with_its_price_in_minor_units_and_its_grace_in_seconds(): void
    {
        $this->holding(PermissionKey::MoneyPlanManage);
        $this->api->answer('POST', '/api/v1/plans', 201, self::plan(self::PLAN));

        $this->post('/admin/plans', [
            'name' => 'Plan A', 'price' => ['amount' => '2500', 'currency' => 'USD'], 'term' => 'monthly',
            'peopleCovered' => '2', 'gracePeriodDays' => '14', 'allowsPause' => '1',
        ])->assertRedirect('http://localhost/admin/plans/'.self::PLAN)->assertSessionHas('adminDone', 'The plan was made.');

        $this->assertSame([
            'name' => 'Plan A', 'price' => ['amount' => 2500, 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => 2,
            'gracePeriodSeconds' => 1209600, 'needsApproval' => false, 'allowsPause' => true, 'publicCanBuy' => false,
        ], $this->api->callsTo('POST', '/api/v1/plans')[0]['body']);
    }

    public function test_a_number_that_cannot_be_sent_is_marked_on_its_field_and_nothing_is_called(): void
    {
        $this->holding(PermissionKey::MoneyPlanManage);

        $this->post('/admin/plans', ['name' => 'Plan A', 'price' => ['amount' => '25.00', 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => '1', 'gracePeriodDays' => 'two'])
            ->assertRedirect('http://localhost/admin/plans/new');
        $page = $this->get('/admin/plans/new')->assertOk();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/plans'));
        $this->assertMatchesRegularExpression('/is-invalid" id="plan-price-amount"/', (string) $page->getContent());
        $this->assertMatchesRegularExpression('/is-invalid" id="plan-gracePeriodDays"/', (string) $page->getContent());
        $page->assertSee('value="25.00"', false);
        self::assertEveryFormCarriesTheToken($page);
    }

    public function test_a_plan_is_shown_and_changed_and_a_refusal_comes_back_in_the_apis_words(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::MembersMembershipList);
        $path = '/api/v1/plans/'.self::PLAN;
        $this->api->always('GET', $path, 200, self::plan(self::PLAN, ['needsApproval' => true]));
        $this->api->answer('PATCH', $path, 200, self::plan(self::PLAN));
        $this->api->answer('PATCH', $path, 409, self::refusal('stillDependedOn', 'Memberships on this plan still depend on its term.'));

        $page = $this->get('/admin/plans/'.self::PLAN)->assertOk();
        $this->post('/admin/plans/'.self::PLAN, ['name' => 'Renamed', 'price' => ['amount' => '3000', 'currency' => 'USD'], 'term' => 'yearly', 'peopleCovered' => '1', 'gracePeriodDays' => '0', 'needsApproval' => '1', 'allowsPause' => '1', 'publicCanBuy' => '1'])
            ->assertSessionHas('adminDone', 'The plan was changed.');
        $this->post('/admin/plans/'.self::PLAN, ['name' => 'Renamed', 'price' => ['amount' => '3000', 'currency' => 'USD'], 'term' => 'yearly', 'peopleCovered' => '1', 'gracePeriodDays' => '0'])->assertStatus(303);

        $page->assertSee('14 days')->assertSee('value="14"', false)->assertSee('href="http://localhost/admin/memberships?planId='.self::PLAN.'"', false);
        $this->assertSame(['name' => 'Renamed', 'price' => ['amount' => 3000, 'currency' => 'USD'], 'term' => 'yearly', 'peopleCovered' => 1, 'gracePeriodSeconds' => 0, 'needsApproval' => true, 'allowsPause' => true, 'publicCanBuy' => true], $this->api->callsTo('PATCH', $path)[0]['body']);
        $this->get('/admin/plans/'.self::PLAN)->assertSee('Memberships on this plan still depend on its term.');
    }

    public function test_a_plan_the_api_does_not_find_is_its_refusal(): void
    {
        $this->holding(PermissionKey::MembersPlanView);
        $this->api->answer('GET', '/api/v1/plans/'.self::PLAN, 404, self::refusal('notFound', 'That was not found.'));

        $this->get('/admin/plans/'.self::PLAN)->assertNotFound()->assertSee('That was not found.');
    }

    public function test_the_memberships_send_their_filters_and_sort_and_page_with_the_cursor(): void
    {
        $this->holding(PermissionKey::MembersMembershipList);
        $this->api->answer('GET', '/api/v1/memberships', 200, self::page([self::membership(self::MEMBERSHIP, ['standing' => 'grace'])], 'membershipsNext'));

        $page = $this->get('/admin/memberships?planId='.self::PLAN.'&standing=grace&householdId=HouseHouseHouseHouse01&sort=-paidThrough&standing2=x')->assertOk();

        $this->assertSame(['planId' => self::PLAN, 'standing' => 'grace', 'householdId' => 'HouseHouseHouseHouse01', 'sort' => '-paidThrough'], $this->api->callsTo('GET', '/api/v1/memberships')[0]['query']);
        $page->assertSee('Sample Person')->assertSee('Grace')->assertSee('cursor=membershipsNext', false)->assertSee('Only one household');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/plans'), 'No plans are asked of a person who may not see them.');
    }

    public function test_a_membership_shows_why_it_was_assigned_and_what_the_import_source_is_in_charge_of(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $this->api->answer('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP, [
            'inChargeElsewhere' => true,
            'assignment' => ['kind' => 'scholarship', 'reason' => 'Volunteers on open nights.', 'assignedByPersonId' => self::ME],
        ]));

        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();

        $page->assertSee('Scholarship')->assertSee('Volunteers on open nights.')->assertSee('data-testid="inChargeElsewhere"', false)->assertSee('read-only here');
    }

    public function test_a_membership_assigned_with_no_reason_shown_omits_it(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $this->api->answer('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP, ['assignment' => ['kind' => 'volunteer']]));

        $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk()->assertSee('Volunteer')->assertDontSee('data-testid="assignmentReason"', false)->assertDontSee('read-only here');
    }

    public function test_assigning_a_membership_asks_for_a_recent_proof_then_sends_what_was_entered(): void
    {
        $this->holding(PermissionKey::MembersMembershipAssign);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER, ['name' => 'To Assign']));
        $this->api->answer('GET', '/api/v1/plans', 200, self::page([self::plan(self::PLAN)]));
        $this->api->answer('POST', '/api/v1/memberships', 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/freshProofRequests', 201, ['id' => 'ProofProofProofProof01', 'proofAddress' => 'https://signin.mh.test/signIn/freshProof/x', 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('POST', '/api/v1/memberships', 201, self::membership(self::MEMBERSHIP));
        $entered = ['personId' => self::OTHER, 'planId' => self::PLAN, 'kind' => 'sponsored', 'reason' => 'A sponsor pays for a year.', 'endsOn' => ''];

        $form = $this->get('/admin/memberships/new?personId='.self::OTHER)->assertOk();
        $this->post('/admin/memberships', $entered)->assertStatus(303)->assertRedirectContains('/freshProof/prove?state=');
        $this->post('/admin/memberships', $entered)->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP);

        $form->assertSee('For To Assign')->assertSee('Sample plan')->assertSee('value="scholarship"', false);
        self::assertEveryFormCarriesTheToken($form);
        $proof = $this->api->callsTo('POST', '/api/v1/freshProofRequests')[0]['body'];
        $this->assertIsArray($proof);
        $this->assertSame('assignMembership', $proof['operationId']);
        $this->assertSame([], $proof['pathParameters']);
        $this->assertSame(['personId' => self::OTHER, 'planId' => self::PLAN, 'kind' => 'sponsored', 'reason' => 'A sponsor pays for a year.', 'endsOn' => null], $this->api->callsTo('POST', '/api/v1/memberships')[1]['body']);
    }

    public function test_a_kind_not_in_the_list_is_marked_and_a_refused_person_is_the_apis_refusal(): void
    {
        $this->holding(PermissionKey::MembersMembershipAssign);
        $this->api->answer('GET', '/api/v1/people/'.self::OTHER, 404, self::refusal('notFound', 'That was not found.'));

        $this->post('/admin/memberships', ['personId' => self::OTHER, 'planId' => self::PLAN, 'kind' => 'gift', 'reason' => 'x'])
            ->assertSessionHas('adminRefusal.fields.kind', 'Choose what kind of membership it is.');
        $this->get('/admin/memberships/new?personId='.self::OTHER)->assertNotFound()->assertSee('That was not found.');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/memberships'));
        $this->get('/admin/memberships/new')->assertOk()->assertSee('A membership is assigned from the person');
    }
}
