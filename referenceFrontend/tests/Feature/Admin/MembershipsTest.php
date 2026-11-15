<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FreshProofs;

/**
 * Plans listed, made and changed, and memberships listed, read and assigned (docs/design.md MEM-3,
 * MEM-6, MEM-11, MIG-25): what each sends the API and shows of its answers, the filters as links, the
 * way from the memberships to the plans, and New plan as a modal's page.
 */
final class MembershipsTest extends AdminTestCase
{
    private const string PLAN = 'PlanPlanPlanPlanPlan01';

    private const string MEMBERSHIP = 'MemberMemberMember0001';

    /** The header the modal's script sends. */
    private const array FROM_MODAL = [AnswerModal::HEADER => '1'];

    public function test_the_plans_are_listed_and_paged_and_offered_in_the_menu_to_who_may_see_them(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage);
        $this->api->answer('GET', '/api/v1/plans', 200, self::page([self::plan(self::PLAN, ['term' => 'yearly'])], 'plansNext'));

        $page = $this->get('/admin/plans')->assertOk();

        $page->assertSee('Sample plan')->assertSee('data-testid="planPrice" data-label="Price">$25.00 a year</td>', false)->assertDontSee('2500 USD')->assertSee('Every year');
        $page->assertSee('href="http://localhost/admin/plans/new" data-mh-modal data-testid="newPlan">New plan</a>', false);
        $page->assertSee('<th scope="col">Price</th>', false)->assertSee('<th scope="col">Renews</th>', false)->assertSee('1 person')->assertSee('14 days')->assertDontSee('minor units');
        $page->assertSee('href="http://localhost/admin/plans?cursor=plansNext"', false);
        $page->assertSee('<span class="nav-link-title">Plans</span>', false)->assertDontSee('<span class="nav-link-title">Memberships</span>', false);
        self::assertNothingInline($page);
    }

    public function test_a_new_plan_typed_in_whole_units_is_sent_with_its_price_in_minor_units_and_its_grace_in_seconds(): void
    {
        $this->holding(PermissionKey::MoneyPlanManage);
        $this->api->answer('POST', '/api/v1/plans', 201, self::plan(self::PLAN));

        $this->post('/admin/plans', [
            'name' => 'Plan A', 'price' => ['amount' => '25.00', 'currency' => 'USD'], 'term' => 'monthly',
            'peopleCovered' => '2', 'gracePeriodDays' => '14', 'allowsPause' => '1',
        ])->assertRedirect('http://localhost/admin/plans/'.self::PLAN)->assertSessionHas('admin.done', 'The plan was made.');

        $this->assertSame([
            'name' => 'Plan A', 'price' => ['amount' => 2500, 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => 2,
            'gracePeriodSeconds' => 1209600, 'needsApproval' => false, 'allowsPause' => true, 'publicCanBuy' => false,
        ], $this->api->callsTo('POST', '/api/v1/plans')[0]['body']);
    }

    public function test_a_number_that_cannot_be_sent_is_marked_on_its_field_and_nothing_is_called(): void
    {
        $this->holding(PermissionKey::MoneyPlanManage);

        $this->post('/admin/plans', ['name' => 'Plan A', 'price' => ['amount' => '25.005', 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => '1', 'gracePeriodDays' => 'two'])
            ->assertRedirect('http://localhost/admin/plans/new');
        $page = $this->get('/admin/plans/new')->assertOk();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/plans'));
        $this->assertMatchesRegularExpression('/is-invalid" id="plan-price-amount"/', (string) $page->getContent());
        $this->assertMatchesRegularExpression('/is-invalid" id="plan-gracePeriodDays"/', (string) $page->getContent());
        $page->assertSee('value="25.005"', false)->assertSee('Enter an amount, with at most 2 digits after the point.');
        self::assertEveryFormCarriesTheToken($page);
    }

    public function test_a_grace_period_too_long_to_count_in_seconds_is_marked_on_its_field_and_nothing_is_called(): void
    {
        $this->holding(PermissionKey::MoneyPlanManage);

        $this->post('/admin/plans', ['name' => 'Plan A', 'price' => ['amount' => '25', 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => '1', 'gracePeriodDays' => '999999999999999999'])
            ->assertRedirect('http://localhost/admin/plans/new')
            ->assertSessionHas('admin.refusal.fields.gracePeriodSeconds', 'That is too many days.');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/plans'));
    }

    public function test_a_plan_is_shown_in_whole_units_and_a_change_sends_only_what_was_typed_otherwise(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::MembersMembershipList);
        $path = '/api/v1/plans/'.self::PLAN;
        $this->api->always('GET', $path, 200, self::plan(self::PLAN, ['needsApproval' => true]));
        $this->api->answer('PATCH', $path, 200, self::plan(self::PLAN));
        $this->api->answer('PATCH', $path, 409, self::refusal('stillDependedOn', 'Memberships on this plan still depend on its term.'));

        $page = $this->get('/admin/plans/'.self::PLAN)->assertOk();
        $this->post('/admin/plans/'.self::PLAN, self::planForm(['name' => 'Renamed', 'price' => ['amount' => '30', 'currency' => 'USD'], 'publicCanBuy' => '0']))
            ->assertSessionHas('admin.done', 'The plan was changed.');
        $this->post('/admin/plans/'.self::PLAN, self::planForm(['term' => 'yearly']))->assertStatus(303);

        $page->assertSee('data-testid="price">$25.00 a month', false)->assertSee('value="25.00"', false)->assertSee('14 days')->assertSee('value="14"', false);
        $page->assertSee('name="drawn[price][amount]" value="25.00"', false)->assertSee('href="http://localhost/admin/memberships?planId='.self::PLAN.'"', false);
        $this->assertSame(['name' => 'Renamed', 'price' => ['amount' => 3000, 'currency' => 'USD'], 'publicCanBuy' => false], $this->api->callsTo('PATCH', $path)[0]['body']);
        $this->assertSame(['term' => 'yearly'], $this->api->callsTo('PATCH', $path)[1]['body']);
        $this->get('/admin/plans/'.self::PLAN)->assertSee('Memberships on this plan still depend on its term.');
    }

    public function test_a_save_from_a_page_drawn_before_another_change_does_not_put_it_back_and_nothing_changed_calls_nothing(): void
    {
        $this->holding(PermissionKey::MoneyPlanManage);
        $path = '/api/v1/plans/'.self::PLAN;
        $this->api->answer('PATCH', $path, 200, self::plan(self::PLAN));

        $this->post('/admin/plans/'.self::PLAN, self::planForm([], ['gracePeriodDays' => '0']))->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->post('/admin/plans/'.self::PLAN, self::planForm(['peopleCovered' => '2'], ['gracePeriodDays' => '0']))->assertSessionHas('admin.done', 'The plan was changed.');

        $this->assertCount(1, $this->api->callsTo('PATCH', $path));
        $this->assertSame(['peopleCovered' => 2], $this->api->callsTo('PATCH', $path)[0]['body'], 'A grace period of part of a day, drawn as 0 days and not changed, is not sent.');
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
        $page->assertSee('Sample Person')->assertSee('<span class="badge bg-warning-lt">Payment late (grace period)</span>', false)->assertSee('cursor=membershipsNext', false)->assertSee('Showing one household\'s memberships.', false);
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

        $page->assertSee('Scholarship')->assertSee('Volunteers on open nights.')->assertSee('data-testid="inChargeElsewhere"', false)->assertSee('managed in the system you are importing from');
    }

    public function test_a_membership_assigned_with_no_reason_shown_omits_it(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $this->api->answer('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP, ['assignment' => ['kind' => 'volunteer']]));

        $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk()->assertSee('Volunteer')->assertDontSee('data-testid="assignmentReason"', false)->assertDontSee('managed in the system you are importing from');
    }

    public function test_assigning_a_membership_asks_for_a_recent_proof_then_sends_what_was_entered_under_one_idempotency_key(): void
    {
        $this->holding(PermissionKey::MembersMembershipAssign);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER, ['name' => 'To Assign']));
        $this->api->answer('GET', '/api/v1/plans', 200, self::page([self::plan(self::PLAN)]));
        $this->api->answer('POST', '/api/v1/memberships', 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendProofs', 200, ['id' => 'ProofProofProofProof01', 'action' => 'Assign a membership.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('POST', '/api/v1/frontendProofs/ProofProofProofProof01/answers', 204);
        $this->api->answer('POST', '/api/v1/memberships', 201, self::membership(self::MEMBERSHIP));

        $form = $this->get('/admin/people/'.self::OTHER.'/memberships/new')->assertOk();
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $form->getContent(), $found), 'The form carries an idempotency key the page drew.');
        $entered = ['planId' => self::PLAN, 'kind' => 'sponsored', 'reason' => 'A sponsor pays for a year.', 'endsOn' => '', 'idempotencyKey' => $found[1] ?? ''];
        $this->from('/admin/people/'.self::OTHER.'/memberships/new')->post('/admin/people/'.self::OTHER.'/memberships', $entered)->assertStatus(303)->assertRedirect('/admin/people/'.self::OTHER.'/memberships/new');
        $this->post('/admin/people/'.self::OTHER.'/memberships', $this->confirmed())->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP);

        $form->assertSee('For To Assign')->assertSee('Sample plan')->assertSee('value="scholarship"', false);
        $form->assertSee('action="http://localhost/admin/people/'.self::OTHER.'/memberships" data-testid="assignForm">', false)->assertDontSee('name="personId"', false);
        self::assertEveryFormCarriesTheToken($form);
        self::assertNothingInline($form);
        $proof = $this->api->callsTo('POST', '/api/v1/frontendProofs')[0]['body'];
        $this->assertIsArray($proof);
        $this->assertSame('assignMembership', $proof['operationId']);
        $this->assertSame([], $proof['pathParameters']);
        $sent = $this->api->callsTo('POST', '/api/v1/memberships');
        $this->assertSame(['personId' => self::OTHER, 'planId' => self::PLAN, 'kind' => 'sponsored', 'reason' => 'A sponsor pays for a year.', 'endsOn' => null], $sent[1]['body']);
        $this->assertSame([$found[1] ?? '', $found[1] ?? ''], [$sent[0]['headers']['Idempotency-Key'], $sent[1]['headers']['Idempotency-Key']], 'The sending after the proof carries the same key.');
    }

    public function test_after_an_assignment_whose_outcome_is_not_known_the_form_keeps_its_key_and_otherwise_draws_a_new_one(): void
    {
        $this->holding(PermissionKey::MembersMembershipAssign);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan(self::PLAN)]));
        $this->api->answer('POST', '/api/v1/memberships', 503, self::refusal('unavailable', 'The system cannot answer just now. Try again in a minute.'));
        $this->api->answer('POST', '/api/v1/memberships', 422, self::refusal('unknownReference', 'There is no such plan.', ['planId' => 'There is no such plan.']));
        $sent = str_repeat('ef', 16);
        $entered = ['planId' => self::PLAN, 'kind' => 'volunteer', 'reason' => 'Runs the open night.', 'idempotencyKey' => $sent];

        $this->post('/admin/people/'.self::OTHER.'/memberships', $entered)->assertRedirect('http://localhost/admin/people/'.self::OTHER.'/memberships/new');
        $again = $this->get('/admin/people/'.self::OTHER.'/memberships/new')->assertOk();
        $this->post('/admin/people/'.self::OTHER.'/memberships', $entered)->assertRedirect('http://localhost/admin/people/'.self::OTHER.'/memberships/new');
        $afterRefusal = $this->get('/admin/people/'.self::OTHER.'/memberships/new')->assertOk();

        $again->assertSee('name="idempotencyKey" value="'.$sent.'"', false)->assertSee('The system cannot answer just now.');
        $afterRefusal->assertDontSee('name="idempotencyKey" value="'.$sent.'"', false)->assertSee('There is no such plan.');
    }

    public function test_after_an_assignment_the_transport_cut_off_the_form_drawn_next_carries_the_key_that_was_sent(): void
    {
        $this->holding(PermissionKey::MembersMembershipAssign);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan(self::PLAN)]));
        $this->api->cutOff('POST', '/api/v1/memberships');
        $sent = str_repeat('ab', 16);

        $this->post('/admin/people/'.self::OTHER.'/memberships', ['planId' => self::PLAN, 'kind' => 'volunteer', 'reason' => 'Runs the open night.', 'idempotencyKey' => $sent])
            ->assertRedirect('http://localhost/admin/people/'.self::OTHER.'/memberships/new');
        $again = $this->get('/admin/people/'.self::OTHER.'/memberships/new')->assertOk();

        $again->assertSee('may have gone through')->assertSee('name="idempotencyKey" value="'.$sent.'"', false);
        $this->assertSame($sent, $this->api->callsTo('POST', '/api/v1/memberships')[0]['headers']['Idempotency-Key'] ?? null);
    }

    public function test_an_assigned_membership_is_ended_through_a_recent_proof_with_its_reason_and_last_day(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersMembershipAssign);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->always('GET', $path, 200, self::membership(self::MEMBERSHIP, ['assignment' => ['kind' => 'volunteer', 'reason' => 'Assigned twice by a slip.', 'assignedByPersonId' => self::ME, 'endReason' => null]]));
        $this->api->answer('PUT', $path.'/end', 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendProofs', 200, ['id' => 'ProofProofProofProof01', 'action' => 'Assign a membership.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('POST', '/api/v1/frontendProofs/ProofProofProofProof01/answers', 204);
        $this->api->answer('PUT', $path.'/end', 200, self::membership(self::MEMBERSHIP, ['endsOn' => self::on('-1 day')]));
        $entered = ['reason' => 'The second of two.', 'endsOn' => ''];

        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();
        $this->from('/admin/memberships/'.self::MEMBERSHIP)->post('/admin/memberships/'.self::MEMBERSHIP.'/end', $entered)->assertRedirect('/admin/memberships/'.self::MEMBERSHIP);
        $this->post('/admin/memberships/'.self::MEMBERSHIP.'/end', $this->confirmed())
            ->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP)->assertSessionHas('admin.done', 'The membership was ended.');

        $page->assertSee('data-testid="endForm"', false)->assertSee('action="http://localhost/admin/memberships/'.self::MEMBERSHIP.'/end"', false);
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
        $proof = $this->api->callsTo('POST', '/api/v1/frontendProofs')[0]['body'];
        $this->assertIsArray($proof);
        $this->assertSame(['endMembership', ['membershipId' => self::MEMBERSHIP]], [$proof['operationId'], $proof['pathParameters']]);
        $this->assertSame(['reason' => 'The second of two.'], $this->api->callsTo('PUT', $path.'/end')[1]['body'], 'Left empty, the last day is not sent: it ends at once.');
    }

    public function test_a_last_day_is_sent_and_an_end_the_api_refuses_is_shown_beside_the_form_in_its_words(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersMembershipAssign);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->always('GET', $path, 200, self::membership(self::MEMBERSHIP, ['endsOn' => self::on('+5 days'), 'assignment' => ['kind' => 'sponsored']]));
        $this->api->answer('PUT', $path.'/end', 422, self::refusal('endOnlyEarlier', 'An end moves earlier, never later: this membership\'s last day is '.self::on('+5 days').'.'));

        $this->post('/admin/memberships/'.self::MEMBERSHIP.'/end', ['reason' => 'Moved away.', 'endsOn' => self::on('+9 days')])->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP);
        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();

        $this->assertSame(['reason' => 'Moved away.', 'endsOn' => self::on('+9 days')], $this->api->callsTo('PUT', $path.'/end')[0]['body']);
        $page->assertSee('data-code="endOnlyEarlier"', false)->assertSee('An end moves earlier, never later')->assertSee('value="'.self::on('+9 days').'"', false)->assertSee('Moved away.');
    }

    public function test_the_end_form_is_offered_only_for_an_assigned_membership_this_system_keeps_to_who_may_assign(): void
    {
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersMembershipAssign);
        $this->api->answer('GET', $path, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('GET', $path, 200, self::membership(self::MEMBERSHIP, ['inChargeElsewhere' => true, 'assignment' => ['kind' => 'volunteer']]));

        $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk()->assertDontSee('data-testid="endForm"', false);
        $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk()->assertDontSee('data-testid="endForm"', false);
    }

    public function test_the_end_form_is_not_offered_to_a_person_who_may_not_assign(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $this->api->answer('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP, ['assignment' => ['kind' => 'volunteer']]));

        $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk()->assertDontSee('data-testid="endForm"', false);
    }

    public function test_a_membership_ended_early_shows_why_and_a_households_shows_who_pays_and_when_the_source_last_brought_it(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $this->api->answer('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP, [
            'householdId' => 'HouseHouseHouseHouse01',
            'person' => ['id' => self::THIRD, 'name' => 'The Payer'],
            'endsOn' => self::on('-1 day'),
            'inChargeElsewhere' => true,
            'lastBroughtAt' => self::at('-6 hours'),
            'assignment' => ['kind' => 'scholarship', 'endReason' => 'Assigned to the wrong household.'],
        ]));

        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();

        $page->assertSee('Assigned to the wrong household.')->assertSee('data-testid="endReason"', false);
        $page->assertSee('Paid for by')->assertSee('The Payer')->assertSee('href="http://localhost/admin/memberships?householdId=HouseHouseHouseHouse01"', false);
        $page->assertSee('data-testid="lastBroughtAt"', false)->assertSee(self::shown('-6 hours'));
    }

    public function test_the_memberships_list_says_which_cover_a_household_and_is_answered_as_its_refusal(): void
    {
        $this->holding(PermissionKey::MembersMembershipList);
        $this->api->answer('GET', '/api/v1/memberships', 200, self::page([
            self::membership(self::MEMBERSHIP, ['householdId' => 'HouseHouseHouseHouse01', 'person' => ['id' => self::THIRD, 'name' => 'The Payer']]),
            self::membership('MemberMemberMember0002'),
        ]));
        $this->api->answer('GET', '/api/v1/memberships', 429, self::refusal('overLimit', 'Too many calls just now. Wait a minute.'));

        $list = $this->get('/admin/memberships')->assertOk();
        $this->get('/admin/memberships')->assertStatus(429)->assertSee('Too many calls just now. Wait a minute.');

        $list->assertSee('<th scope="col">Member</th>', false)->assertSee('The Payer');
        $paidThrough = new \DateTimeImmutable(self::on('+20 days'));
        $list->assertSee('data-label="Paid through">'.$paidThrough->format('j M Y').'</td>', false)->assertDontSee('>'.self::on('+20 days').'<', false);
        $this->assertSame(1, substr_count((string) $list->getContent(), 'data-testid="householdMembership"'));
    }

    public function test_a_later_page_of_memberships_is_asked_with_its_cursor_as_the_cursor(): void
    {
        $this->holding(PermissionKey::MembersMembershipList);
        $this->api->answer('GET', '/api/v1/memberships', 200, self::page([self::membership(self::MEMBERSHIP)]));

        $this->get('/admin/memberships?cursor=pageTwo&standing=good')->assertOk()->assertSee('First page');

        $this->assertSame(['standing' => 'good', 'cursor' => 'pageTwo'], $this->api->callsTo('GET', '/api/v1/memberships')[0]['query']);
    }

    public function test_the_assign_form_carries_one_idempotency_key_through_the_proof_and_a_sending_again(): void
    {
        $this->holding(PermissionKey::MembersMembershipAssign);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER, ['name' => 'To Assign']));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan(self::PLAN)]));
        $this->api->answer('POST', '/api/v1/memberships', 403, self::refusal('freshProofNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendProofs', 200, ['id' => 'ProofProofProofProof01', 'action' => 'Assign a membership.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('POST', '/api/v1/frontendProofs/ProofProofProofProof01/answers', 204);
        $this->api->answer('POST', '/api/v1/memberships', 503, self::refusal('unavailable', 'The system cannot answer just now.'));
        $this->api->answer('POST', '/api/v1/memberships', 201, self::membership(self::MEMBERSHIP));

        $form = $this->get('/admin/people/'.self::OTHER.'/memberships/new')->assertOk();
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $form->getContent(), $found), 'The form carries an idempotency key the page drew.');
        $key = $found[1] ?? '';
        $entered = ['planId' => self::PLAN, 'kind' => 'sponsored', 'reason' => 'A sponsor pays for a year.', 'endsOn' => '', 'idempotencyKey' => $key];
        $this->from('/admin/people/'.self::OTHER.'/memberships/new')->post('/admin/people/'.self::OTHER.'/memberships', $entered)->assertStatus(303);
        $this->from('/admin/people/'.self::OTHER.'/memberships/new')->post('/admin/people/'.self::OTHER.'/memberships', $this->confirmed())->assertRedirect('http://localhost/admin/people/'.self::OTHER.'/memberships/new');
        $again = $this->get('/admin/people/'.self::OTHER.'/memberships/new')->assertOk();
        $this->post('/admin/people/'.self::OTHER.'/memberships', $entered)->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP);
        $fresh = $this->get('/admin/people/'.self::OTHER.'/memberships/new')->assertOk();

        $again->assertSee('name="idempotencyKey" value="'.$key.'"', false);
        $fresh->assertDontSee('value="'.$key.'"', false);
        $keys = array_map(static fn (array $call): mixed => $call['headers']['Idempotency-Key'] ?? null, $this->api->callsTo('POST', '/api/v1/memberships'));
        $this->assertSame([$key, $key, $key], $keys, 'One key, from the first sending through the proof to the sending again after an answer that did not arrive.');
    }

    public function test_a_kind_not_in_the_list_is_marked_and_a_refused_person_is_the_apis_refusal(): void
    {
        $this->holding(PermissionKey::MembersMembershipAssign);
        $this->api->answer('GET', '/api/v1/people/'.self::OTHER, 404, self::refusal('notFound', 'That was not found.'));

        $this->post('/admin/people/'.self::OTHER.'/memberships', ['planId' => self::PLAN, 'kind' => 'gift', 'reason' => 'x'])
            ->assertRedirect('http://localhost/admin/people/'.self::OTHER.'/memberships/new')
            ->assertSessionHas('admin.refusal.fields.kind', 'Choose what kind of membership it is.');
        $this->get('/admin/people/'.self::OTHER.'/memberships/new')->assertNotFound()->assertSee('That was not found.');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/memberships'));
    }

    public function test_the_person_an_assignment_is_for_is_the_one_its_address_names(): void
    {
        $this->holding(PermissionKey::MembersMembershipAssign);
        $this->api->answer('POST', '/api/v1/memberships', 201, self::membership(self::MEMBERSHIP));

        $this->post('/admin/people/'.self::OTHER.'/memberships', ['personId' => self::THIRD, 'planId' => self::PLAN, 'kind' => 'volunteer', 'reason' => 'Runs the open night.'])
            ->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP);

        $body = $this->api->callsTo('POST', '/api/v1/memberships')[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame(self::OTHER, $body['personId']);
    }

    public function test_the_memberships_lead_to_the_plans_and_offer_a_new_plan_in_a_modal_to_who_may_make_one(): void
    {
        $this->holding(PermissionKey::MembersMembershipList, PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage);
        $this->api->answer('GET', '/api/v1/memberships', 200, self::page([self::membership(self::MEMBERSHIP)]));
        $this->api->answer('GET', '/api/v1/plans', 200, self::page([self::plan(self::PLAN)]));

        $page = $this->get('/admin/memberships')->assertOk();

        $html = (string) $page->getContent();
        $actions = strstr((string) strstr($html, '<div class="mh-page-header__actions">'), '</div>', true);
        $this->assertIsString($actions, 'The page header holds the actions, ahead of the list.');
        $this->assertStringContainsString('<a class="btn btn-outline-secondary" href="http://localhost/admin/plans" data-testid="plansLink">Plans</a>', $actions);
        $this->assertStringContainsString('<a class="btn btn-primary" href="http://localhost/admin/plans/new" data-mh-modal data-testid="newPlan">New plan</a>', $actions);
        $this->assertLessThan(strpos($html, 'data-testid="memberships"'), strpos($html, 'data-testid="newPlan"'));
        self::assertNothingInline($page);
    }

    public function test_the_memberships_offer_no_way_to_the_plans_to_who_may_not_see_or_make_them(): void
    {
        $this->holding(PermissionKey::MembersMembershipList);
        $this->api->answer('GET', '/api/v1/memberships', 200, self::page([self::membership(self::MEMBERSHIP)]));

        $page = $this->get('/admin/memberships')->assertOk();

        $page->assertDontSee('data-testid="plansLink"', false)->assertDontSee('data-testid="newPlan"', false)->assertDontSee('mh-page-header__actions', false);
        $page->assertDontSee('data-testid="planChips"', false);
    }

    public function test_each_filter_of_the_memberships_is_a_link_that_keeps_the_others_drops_the_page_and_marks_what_is_chosen(): void
    {
        $this->holding(PermissionKey::MembersMembershipList, PermissionKey::MembersPlanView);
        $this->api->answer('GET', '/api/v1/memberships', 200, self::page([self::membership(self::MEMBERSHIP, ['standing' => 'lapsed'])]));
        $this->api->answer('GET', '/api/v1/plans', 200, self::page([self::plan(self::PLAN), self::plan('PlanPlanPlanPlanPlan02', ['name' => 'Second plan'])]));

        $page = $this->get('/admin/memberships?standing=lapsed&planId='.self::PLAN.'&cursor=pageTwo')->assertOk();

        $page->assertDontSee('<form method="get"', false)->assertDontSee('<select', false);
        $chips = static fn (string $query, string $label, bool $chosen = false): string => '<a class="mh-chip" href="http://localhost/admin/memberships'.$query.'" '.($chosen ? ' aria-current="true" ' : '').'>'.$label.'</a>';
        $page->assertSee($chips('?planId=PlanPlanPlanPlanPlan02&amp;standing=lapsed', 'Second plan'), false);
        $page->assertSee($chips('?planId='.self::PLAN.'&amp;standing=lapsed', 'Sample plan', true), false);
        $page->assertSee($chips('?standing=lapsed', 'Every plan'), false);
        $page->assertSee($chips('?planId='.self::PLAN.'&amp;standing=lapsed', 'Lapsed', true), false);
        $page->assertSee($chips('?planId='.self::PLAN.'&amp;standing=grace', 'Payment late (grace period)'), false);
        $page->assertSee($chips('?planId='.self::PLAN, 'Every standing'), false);
        $page->assertSee($chips('?planId='.self::PLAN.'&amp;standing=lapsed&amp;sort=-paidThrough', 'Paid through, latest first'), false);
        $page->assertSee($chips('?planId='.self::PLAN.'&amp;standing=lapsed', 'Default order', true), false);
        $page->assertDontSee('cursor=pageTwo&amp;', false);
        $page->assertSee('<span class="badge bg-danger-lt">Lapsed</span>', false);
    }

    public function test_an_empty_list_of_memberships_says_so_and_with_a_filter_on_offers_every_membership(): void
    {
        $this->holding(PermissionKey::MembersMembershipList);
        $this->api->answer('GET', '/api/v1/memberships', 200, self::page([]));
        $this->api->answer('GET', '/api/v1/memberships', 200, self::page([]));

        $none = $this->get('/admin/memberships')->assertOk();
        $filtered = $this->get('/admin/memberships?standing=paused')->assertOk();

        $none->assertSee('data-testid="noMemberships"', false)->assertSee('No membership yet.')->assertDontSee('Show every membership');
        $filtered->assertSee('No memberships match. Try fewer filters.')->assertSee('<a class="btn btn-outline-secondary" href="http://localhost/admin/memberships">Show every membership</a>', false);
    }

    public function test_the_plans_lead_back_to_the_memberships_and_an_empty_list_offers_a_new_plan(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MoneyPlanManage, PermissionKey::MembersMembershipList);
        $this->api->answer('GET', '/api/v1/plans', 200, self::page([]));

        $page = $this->get('/admin/plans')->assertOk();

        $page->assertSee('<a class="mh-page-header__back" href="http://localhost/admin/memberships">', false)->assertSee('Memberships');
        $page->assertSee('data-testid="noPlans"', false)->assertSee('No plan yet.')->assertSee('<a class="btn btn-outline-secondary" href="http://localhost/admin/plans/new" data-mh-modal>New plan</a>', false);
    }

    public function test_the_plans_offer_no_new_plan_and_no_way_back_to_who_may_do_neither(): void
    {
        $this->holding(PermissionKey::MembersPlanView);
        $this->api->answer('GET', '/api/v1/plans', 200, self::page([]));

        $page = $this->get('/admin/plans')->assertOk();

        $page->assertSee('No plan yet.')->assertDontSee('mh-page-header__back', false)->assertDontSee('admin/plans/new', false);
    }

    public function test_the_new_plan_form_asked_for_by_the_modal_is_one_body_with_one_save_and_cancel(): void
    {
        $this->holding(PermissionKey::MoneyPlanManage);

        $page = $this->get('/admin/plans/new', self::FROM_MODAL)->assertOk();

        $html = (string) $page->getContent();
        $this->assertSame(1, substr_count($html, 'data-mh-modal-body'));
        $this->assertSame(1, preg_match('#<section class="mh-modal-page" data-mh-modal-body data-mh-modal-title="New plan".*?</section>#s', $html, $found));
        $body = $found[0] ?? '';
        $this->assertStringContainsString('action="http://localhost/admin/plans" data-testid="planForm">', $body);
        $this->assertStringContainsString('<a class="btn btn-link" href="http://localhost/admin/plans" data-mh-modal-close>Cancel</a>', $body);
        $this->assertSame(1, substr_count($body, 'type="submit"'), 'One Save.');
        $this->assertStringContainsString('>Make the plan</button>', $body);
        $this->assertMatchesRegularExpression('/name="idempotencyKey" value="[0-9a-f]{32}"/', $body);
        $this->assertStringContainsString('<legend class="form-label">Renews</legend>', $body);
        $this->assertStringContainsString('<span>Every month</span>', $body);
        $this->assertStringNotContainsString('<select', $body, 'The term is asked as plain choices.');
        $this->assertStringNotContainsString('data-mh-modal-refusal', $body);
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
    }

    public function test_a_new_plan_refused_from_the_modal_goes_back_to_its_own_page_with_the_refusal_and_what_was_typed(): void
    {
        $this->holding(PermissionKey::MoneyPlanManage);
        $this->api->answer('POST', '/api/v1/plans', 400, self::refusal('malformed', 'Some of what was entered needs another look.', ['name' => 'Give the plan a name.']));

        $this->from('/admin/memberships')->post('/admin/plans', [
            'name' => ' ', 'price' => ['amount' => '40', 'currency' => 'USD'], 'term' => 'yearly', 'peopleCovered' => '2', 'gracePeriodDays' => '7', 'idempotencyKey' => str_repeat('cd', 16),
        ], self::FROM_MODAL)->assertStatus(303)->assertRedirect('http://localhost/admin/plans/new');
        $again = $this->get('/admin/plans/new', self::FROM_MODAL)->assertOk();

        $html = (string) $again->getContent();
        $this->assertMatchesRegularExpression('#<div class="mh-modal__refusal" data-mh-modal-refusal tabindex="-1">\s*<div class="alert alert-danger" role="alert" data-testid="refusal" data-code="malformed">#', $html);
        $again->assertSee('Give the plan a name.')->assertSee('value="40"', false)->assertSee('value="7"', false)->assertSee('value="yearly" checked', false);
        $this->assertSame(1, substr_count($html, 'data-mh-modal-body'), 'The refusal is drawn in the form\'s own body, not over a page of its own.');
    }

    public function test_a_new_plan_saved_from_the_modal_closes_it_and_goes_to_the_plan(): void
    {
        $this->holding(PermissionKey::MoneyPlanManage);
        $this->api->answer('POST', '/api/v1/plans', 201, self::plan(self::PLAN));

        $saved = $this->from('/admin/memberships')->post('/admin/plans', [
            'name' => 'Plan A', 'price' => ['amount' => '25', 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => '1', 'gracePeriodDays' => '14', 'idempotencyKey' => str_repeat('ef', 16),
        ], self::FROM_MODAL);

        $saved->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, 'http://localhost/admin/plans/'.self::PLAN)->assertHeaderMissing('Location');
        $this->assertSame('The plan was made.', session(AdminFeedback::DONE));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/plans'));
        $this->assertSame(str_repeat('ef', 16), $this->api->callsTo('POST', '/api/v1/plans')[0]['headers']['Idempotency-Key'] ?? null);
    }

    public function test_a_plan_page_leads_with_its_memberships_and_tells_its_price_in_plain_words(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersMembershipList);
        $this->api->answer('GET', '/api/v1/plans/'.self::PLAN, 200, self::plan(self::PLAN, ['term' => 'yearly', 'peopleCovered' => 3, 'publicCanBuy' => false]));

        $page = $this->get('/admin/plans/'.self::PLAN)->assertOk();

        $html = (string) $page->getContent();
        $this->assertLessThan(strpos($html, 'data-testid="plan"'), strpos($html, 'data-testid="planMemberships"'), 'The action leads, ahead of the plan.');
        $page->assertSee('data-testid="price">$25.00 a year</dd>', false)->assertSee('Every year')->assertSee('3 people')->assertSee('Assigned by an admin');
        $page->assertDontSee('data-testid="planForm"', false)->assertDontSee('Change the plan');
    }

    public function test_ending_a_membership_early_is_an_are_you_sure_box_drawn_open_again_after_a_refusal(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersMembershipAssign);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->always('GET', $path, 200, self::membership(self::MEMBERSHIP, ['assignment' => ['kind' => 'sponsored']]));
        $this->api->answer('PUT', $path.'/end', 422, self::refusal('endOnlyEarlier', 'An end moves earlier, never later.'));

        $closed = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();
        $this->post('/admin/memberships/'.self::MEMBERSHIP.'/end', ['reason' => 'Moved away.', 'endsOn' => self::on('+9 days')]);
        $open = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();

        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="endMembership" data-mh-confirm-action\s+data-testid="endForm"\s*>#', (string) $closed->getContent());
        $closed->assertSee('<summary class="btn btn-outline-danger">End it early</summary>', false)->assertSee('<button type="submit" class="btn btn-danger">End the membership</button>', false);
        $this->assertMatchesRegularExpression('#data-testid="endForm"\s+open\s*>#', (string) $open->getContent());
        $open->assertSee('An end moves earlier, never later.')->assertSee('>Moved away.</textarea>', false);
    }

    /**
     * The change form as the plan page draws it for the sample plan, with what was typed in place of some
     * fields, and the drawn values it carries.
     *
     * @param  array<string, mixed>  $typed  Fields typed in place of what the page drew.
     * @param  array<string, string>  $drawnInstead  Drawn values in place of the sample plan's.
     * @return array<string, mixed>
     */
    private static function planForm(array $typed, array $drawnInstead = []): array
    {
        $drawn = [
            'name' => 'Sample plan', 'price' => ['amount' => '25.00', 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => '1',
            'gracePeriodDays' => '14', 'needsApproval' => '1', 'allowsPause' => '1', 'publicCanBuy' => '1', ...$drawnInstead,
        ];
        $form = ['name' => $drawn['name'], 'price' => $drawn['price'], 'term' => $drawn['term'], 'peopleCovered' => $drawn['peopleCovered'], 'gracePeriodDays' => $drawn['gracePeriodDays']];
        foreach (['needsApproval', 'allowsPause', 'publicCanBuy'] as $flag) {
            if ($drawn[$flag] === '1') {
                $form[$flag] = '1';
            }
        }
        foreach ($typed as $field => $value) {
            if ($value === '0') {
                unset($form[$field]);
            } else {
                $form[$field] = $value;
            }
        }

        return [...$form, 'drawn' => $drawn];
    }

    /**
     * The answer of the dialog kept for the next page, with a code.
     *
     * @return array<string, string>
     */
    private function confirmed(): array
    {
        $state = session(FreshProofs::DIALOG_KEY.'.state');
        $this->assertIsString($state, 'The dialog was drawn.');

        return [FreshProofs::STATE_FIELD => $state, FreshProofs::WAY_FIELD => 'authenticatorCode', FreshProofs::ANSWER_FIELD => '123456'];
    }
}
