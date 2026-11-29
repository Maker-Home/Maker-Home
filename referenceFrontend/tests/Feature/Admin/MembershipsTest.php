<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Memberships\ShowMembership;
use App\Http\Controllers\Admin\Memberships\ShowPlan;
use App\Http\Middleware\AnswerModal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\MembershipWords;
use App\Support\Kit\NoPermission;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\InPlace;

/**
 * Plans listed, made and changed, and memberships listed, read and assigned (docs/design.md MEM-3,
 * MEM-6, MEM-11, MIG-25): what each sends the API and shows of its answers, the filters as links, the
 * way from the memberships to the plans, and New plan as a modal's page.
 */
final class MembershipsTest extends AdminTestCase
{
    private const string PLAN = 'PlanPlanPlanPlanPlan01';

    /** The version tag of a plan as {@see plan()} gives it, which the plan's form carries. */
    private const string PLAN_TAG = '"r0024204e8560936eef9b5d4c5f915194"';

    private const string MEMBERSHIP = 'MemberMemberMember0001';

    public function test_the_plans_are_listed_and_paged_and_offered_in_the_menu_to_who_may_see_them(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit);
        $this->api->answer('GET', '/api/v1/plans', 200, self::page([self::plan(self::PLAN, ['term' => 'yearly'])], 'plansNext'));

        $page = $this->get('/admin/plans')->assertOk();

        $page->assertSee('Sample plan')->assertSee('data-testid="planPrice" data-label="Price">$25.00 a year</td>', false)->assertDontSee('2500 USD')->assertSee('Every year');
        $page->assertSee('href="http://localhost/admin/plans/new" data-testid="newPlan">New plan</a>', false)->assertDontSee('data-mh-modal data-mh-target="plansList"', false);
        $page->assertSee('href="http://localhost/admin/plans/'.self::PLAN.'?from=%2Fadmin%2Fplans" data-testid="planLink">Sample plan</a>', false);
        $page->assertSee('<th scope="col">Price</th>', false)->assertSee('<th scope="col">Renews</th>', false)->assertSee('1 person')->assertSee('14 days')->assertDontSee('minor units');
        $page->assertSee('href="http://localhost/admin/plans?cursor=plansNext"', false);
        $page->assertSee('<span class="nav-link-title">Plans</span>', false)->assertDontSee('<span class="nav-link-title">Memberships</span>', false);
        self::assertNothingInline($page);
    }

    public function test_a_new_plan_typed_in_whole_units_is_sent_with_its_price_in_minor_units_and_its_grace_in_seconds(): void
    {
        $this->holding(PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit);
        $this->api->answer('POST', '/api/v1/plans', 201, self::plan(self::PLAN));

        $this->post('/admin/plans', [
            'name' => 'Plan A', 'price' => ['amount' => '25.00', 'currency' => 'USD'], 'term' => 'monthly',
            'peopleCovered' => '2', 'gracePeriodDays' => '14', 'needsApproval' => '1',
        ])->assertRedirect('http://localhost/admin/plans/'.self::PLAN)->assertSessionHas('admin.done', 'The plan was created.');

        $this->assertSame([
            'name' => 'Plan A', 'price' => ['amount' => 2500, 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => 2,
            'gracePeriodSeconds' => 1209600, 'needsApproval' => true, 'publicCanBuy' => false,
        ], $this->api->callsTo('POST', '/api/v1/plans')[0]['body']);
    }

    public function test_a_number_that_cannot_be_sent_is_marked_on_its_field_and_nothing_is_called(): void
    {
        $this->holding(PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit);

        $this->post('/admin/plans', ['name' => 'Plan A', 'price' => ['amount' => '25.005', 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => '1', 'gracePeriodDays' => 'two'])
            ->assertRedirect('http://localhost/admin/plans/new');
        $page = $this->get('/admin/plans/new')->assertOk();

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/plans'));
        $this->assertMatchesRegularExpression('/is-invalid" id="plan-price-amount"/', (string) $page->getContent());
        $this->assertMatchesRegularExpression('/is-invalid" id="plan-gracePeriodDays"/', (string) $page->getContent());
        $page->assertSee('value="25.005"', false)->assertSee('Enter an amount, with at most 2 decimal places.');
        self::assertEveryFormCarriesTheToken($page);
    }

    public function test_a_grace_period_too_long_to_count_in_seconds_is_marked_on_its_field_and_nothing_is_called(): void
    {
        $this->holding(PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit);

        $this->post('/admin/plans', ['name' => 'Plan A', 'price' => ['amount' => '25', 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => '1', 'gracePeriodDays' => '999999999999999999'])
            ->assertRedirect('http://localhost/admin/plans/new')
            ->assertSessionHas('admin.refusal.fields.gracePeriodSeconds', 'That is too many days.');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/plans'));
    }

    public function test_a_plan_is_shown_in_whole_units_and_a_change_sends_only_what_was_typed_otherwise(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView);
        $path = '/api/v1/plans/'.self::PLAN;
        $this->api->always('GET', $path, 200, self::plan(self::PLAN, ['needsApproval' => true]));
        $this->api->answer('PATCH', $path, 200, self::plan(self::PLAN));
        $this->api->answer('PATCH', $path, 409, self::refusal('stillDependedOn', 'Memberships on this plan still depend on its term.'));

        $page = $this->get('/admin/plans/'.self::PLAN)->assertOk();
        $this->patch('/admin/plans/'.self::PLAN, self::planForm(['name' => 'Renamed', 'price' => ['amount' => '30', 'currency' => 'USD'], 'publicCanBuy' => '0']))
            ->assertSessionHas('admin.done', 'The plan was changed.');
        $this->patch('/admin/plans/'.self::PLAN, self::planForm(['term' => 'yearly']))->assertRedirect('/admin/plans/'.self::PLAN);

        $page->assertSee('value="25.00"', false)->assertSee('value="14"', false);
        $page->assertSee('name="drawn[price][amount]" value="25.00"', false);
        $page->assertSee('href="http://localhost/admin/people?planId='.self::PLAN.'"', false)->assertSee('People on this plan');
        $this->assertSame(['name' => 'Renamed', 'price' => ['amount' => 3000, 'currency' => 'USD'], 'publicCanBuy' => false], $this->api->callsTo('PATCH', $path)[0]['body']);
        $this->assertSame(['term' => 'yearly'], $this->api->callsTo('PATCH', $path)[1]['body']);
        $this->get('/admin/plans/'.self::PLAN)->assertSee('Memberships on this plan still depend on its term.');
    }

    public function test_a_description_is_typed_on_the_form_sent_with_its_line_breaks_drawn_as_text_and_cleared_when_left_blank(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView);
        $path = '/api/v1/plans/'.self::PLAN;
        $this->api->always('GET', $path, 200, self::plan(self::PLAN, ['description' => "One adult.\n<b>Every</b> day."]));
        $this->api->always('PATCH', $path, 200, self::plan(self::PLAN));
        $this->api->answer('POST', '/api/v1/plans', 201, self::plan(self::PLAN));

        $page = $this->get('/admin/plans/'.self::PLAN)->assertOk();
        $page->assertSee('&lt;b&gt;Every&lt;/b&gt; day.</textarea>', false)->assertDontSee('<b>Every</b>', false);
        $page->assertSee('name="drawn[description]" value="One adult.', false)->assertSee('name="description"', false);

        $this->post('/admin/plans', ['name' => 'Plan A', 'price' => ['amount' => '25.00', 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => '1', 'gracePeriodDays' => '14', 'description' => "Two lines.\r\nThe second."])
            ->assertRedirect();
        $this->assertSame([
            'name' => 'Plan A', 'price' => ['amount' => 2500, 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => 1,
            'gracePeriodSeconds' => 1209600, 'needsApproval' => false, 'publicCanBuy' => false, 'description' => "Two lines.\nThe second.",
        ], $this->api->callsTo('POST', '/api/v1/plans')[0]['body']);

        $drawn = ['description' => "One adult.\n<b>Every</b> day."];
        $this->patch('/admin/plans/'.self::PLAN, self::planForm(['description' => "One adult.\r\n<b>Every</b> day."], $drawn))->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->patch('/admin/plans/'.self::PLAN, self::planForm(['description' => 'Changed.'], $drawn))->assertSessionHas('admin.done', 'The plan was changed.');
        $this->patch('/admin/plans/'.self::PLAN, self::planForm(['description' => '  '], $drawn))->assertSessionHas('admin.done', 'The plan was changed.');
        $this->assertSame([['description' => 'Changed.'], ['description' => null]], array_column($this->api->callsTo('PATCH', $path), 'body'));
    }

    public function test_a_save_from_a_page_drawn_before_another_change_does_not_put_it_back_and_nothing_changed_calls_nothing(): void
    {
        $this->holding(PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit);
        $path = '/api/v1/plans/'.self::PLAN;
        $this->api->answer('PATCH', $path, 200, self::plan(self::PLAN));

        $this->patch('/admin/plans/'.self::PLAN, self::planForm([], ['gracePeriodDays' => '0']))->assertSessionHas('admin.done', 'Nothing was changed.');
        $this->patch('/admin/plans/'.self::PLAN, self::planForm(['peopleCovered' => '2'], ['gracePeriodDays' => '0']))->assertSessionHas('admin.done', 'The plan was changed.');

        $this->assertCount(1, $this->api->callsTo('PATCH', $path));
        $this->assertSame(['peopleCovered' => 2], $this->api->callsTo('PATCH', $path)[0]['body'], 'A grace period of part of a day, drawn as 0 days and not changed, is not sent.');
    }

    public function test_a_plan_the_api_does_not_find_is_its_refusal(): void
    {
        $this->holding(PermissionKey::MembersPlanView);
        $this->api->answer('GET', '/api/v1/plans/'.self::PLAN, 404, self::refusal('notFound', 'That was not found.'));

        $this->get('/admin/plans/'.self::PLAN)->assertNotFound()->assertSee('That was not found.');
    }

    public function test_a_membership_shows_why_it_was_assigned_and_what_the_import_source_is_in_charge_of(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $this->api->answer('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP, [
            'inChargeElsewhere' => true,
            'assignedWithoutCharge' => true, 'assignment' => ['reason' => 'Volunteers on open nights.', 'assignedByPersonId' => self::ME],
        ]));

        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();

        $page->assertSee('<dt class="col-6 col-md-4">Payment</dt><dd class="col-6 col-md-8" data-testid="payment">Sponsored</dd>', false)->assertDontSee('Assigned as');
        $page->assertSee('<dt class="col-6 col-md-4">Assigned by</dt>', false)->assertSee('Volunteers on open nights.')->assertSee('data-testid="inChargeElsewhere"', false)->assertSee('managed in the system you are importing from');
    }

    public function test_a_membership_assigned_with_no_reason_shown_omits_it(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $this->api->answer('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP, ['assignedWithoutCharge' => true]));

        $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk()->assertSee('data-testid="payment">Sponsored', false)->assertDontSee('data-testid="assignmentReason"', false)->assertDontSee('managed in the system you are importing from');
    }

    public function test_a_membership_assigned_to_be_paid_shows_what_any_paid_membership_shows(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $this->api->answer('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP, ['standing' => 'pending', 'startedOn' => null, 'paidThrough' => null]));

        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();

        $page->assertSee('Not started')->assertDontSee('data-testid="payment"', false)->assertDontSee('Sponsored')->assertDontSee('Assigned by')->assertDontSee('data-testid="assignmentReason"', false);
    }

    public function test_assigning_a_membership_asks_for_a_recent_reauthentication_then_sends_what_was_entered_under_one_idempotency_key(): void
    {
        $this->holding(PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER, ['displayName' => 'To Assign']));
        $this->api->answer('GET', '/api/v1/plans', 200, self::page([self::plan(self::PLAN)]));
        $this->api->answer('POST', '/api/v1/memberships', 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, ['id' => 'ProofProofProofProof01', 'etag' => '"r188ab24cee6d6245c50028c0de408d32"', 'action' => 'Assign a membership.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('POST', '/api/v1/frontendReauthentications/ProofProofProofProof01/answers', 204);
        $this->api->answer('POST', '/api/v1/memberships', 201, self::membership(self::MEMBERSHIP));

        $form = $this->get('/admin/people/'.self::OTHER.'/memberships/new')->assertOk();
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $form->getContent(), $found), 'The form carries an idempotency key the page drew.');
        $entered = ['planId' => self::PLAN, 'withoutCharge' => '1', 'reason' => 'A sponsor pays for a year.', 'endsOn' => '', 'idempotencyKey' => $found[1] ?? ''];
        $this->from('/admin/people/'.self::OTHER.'/memberships/new')->post('/admin/people/'.self::OTHER.'/memberships', $entered)->assertStatus(303)->assertRedirect('/admin/people/'.self::OTHER.'/memberships/new');
        $this->post('/admin/people/'.self::OTHER.'/memberships', $this->confirmed())->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP.'?from=%2Fadmin%2Fpeople%2F'.self::OTHER);

        $form->assertSee('For To Assign')->assertSee('Sample plan')->assertSee('>Assign</button>', false)->assertDontSee('No invoice is created');
        $form->assertSee('<legend class="form-label required">Payment</legend>', false)
            ->assertSeeInOrder(['value="0" required', 'Paid by the member', 'An invoice for the first term is created today.', 'value="1" required', 'Sponsored', 'No charge. It starts today.'], false)
            ->assertSee('id="assign-reason-hint">For a sponsored membership.</div>', false)
            ->assertSee('id="assign-endsOn-hint">For a sponsored membership. Leave empty for no end date.</div>', false)
            ->assertDontSee('checked', false)
            ->assertSeeInOrder(['<div data-mh-shown-when="withoutCharge:1" data-testid="sponsoredFields">', 'name="reason"', 'name="endsOn"', '</div>'], false);
        $this->assertMatchesRegularExpression('#<script src="/assets/formFits\.js\?v=\d+" defer></script>#', (string) $form->getContent());
        $form->assertSee('action="http://localhost/admin/people/'.self::OTHER.'/memberships" data-testid="assignForm">', false)->assertDontSee('name="personId"', false);
        self::assertEveryFormCarriesTheToken($form);
        self::assertNothingInline($form);
        $reauthentication = $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body'];
        $this->assertIsArray($reauthentication);
        $this->assertSame('assignMembership', $reauthentication['operationId']);
        $this->assertSame([], $reauthentication['pathParameters']);
        $sent = $this->api->callsTo('POST', '/api/v1/memberships');
        $this->assertSame(['personId' => self::OTHER, 'planId' => self::PLAN, 'withoutCharge' => true, 'reason' => 'A sponsor pays for a year.', 'endsOn' => null], $sent[1]['body']);
        $this->assertSame([$found[1] ?? '', $found[1] ?? ''], [$sent[0]['headers']['Idempotency-Key'], $sent[1]['headers']['Idempotency-Key']], 'The sending after the reauthentication carries the same key.');
    }

    public function test_after_an_assignment_whose_outcome_is_not_known_the_form_keeps_its_key_and_otherwise_draws_a_new_one(): void
    {
        $this->holding(PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan(self::PLAN)]));
        $this->api->answer('POST', '/api/v1/memberships', 503, self::refusal('unavailable', 'The system cannot answer just now. Try again in a minute.'));
        $this->api->answer('POST', '/api/v1/memberships', 422, self::refusal('unknownReference', 'There is no such plan.', ['planId' => 'There is no such plan.']));
        $sent = str_repeat('ef', 16);
        $entered = ['planId' => self::PLAN, 'withoutCharge' => '1', 'reason' => 'Runs the open night.', 'idempotencyKey' => $sent];

        $this->post('/admin/people/'.self::OTHER.'/memberships', $entered)->assertRedirect('http://localhost/admin/people/'.self::OTHER.'/memberships/new');
        $again = $this->get('/admin/people/'.self::OTHER.'/memberships/new')->assertOk();
        $this->post('/admin/people/'.self::OTHER.'/memberships', $entered)->assertRedirect('http://localhost/admin/people/'.self::OTHER.'/memberships/new');
        $afterRefusal = $this->get('/admin/people/'.self::OTHER.'/memberships/new')->assertOk();

        $again->assertSee('name="idempotencyKey" value="'.$sent.'"', false)->assertSee('The system cannot answer just now.');
        $afterRefusal->assertDontSee('name="idempotencyKey" value="'.$sent.'"', false)->assertSee('There is no such plan.');
    }

    public function test_after_an_assignment_the_transport_cut_off_the_form_drawn_next_carries_the_key_that_was_sent(): void
    {
        $this->holding(PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan(self::PLAN)]));
        $this->api->cutOff('POST', '/api/v1/memberships');
        $sent = str_repeat('ab', 16);

        $this->post('/admin/people/'.self::OTHER.'/memberships', ['planId' => self::PLAN, 'withoutCharge' => '1', 'reason' => 'Runs the open night.', 'idempotencyKey' => $sent])
            ->assertRedirect('http://localhost/admin/people/'.self::OTHER.'/memberships/new');
        $again = $this->get('/admin/people/'.self::OTHER.'/memberships/new')->assertOk();

        $again->assertSee('may have gone through')->assertSee('name="idempotencyKey" value="'.$sent.'"', false);
        $this->assertSame($sent, $this->api->callsTo('POST', '/api/v1/memberships')[0]['headers']['Idempotency-Key'] ?? null);
    }

    public function test_an_assigned_membership_is_ended_through_a_recent_reauthentication_with_its_reason_and_last_day(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->always('GET', $path, 200, self::membership(self::MEMBERSHIP, ['assignedWithoutCharge' => true, 'assignment' => ['reason' => 'Assigned twice by a slip.', 'assignedByPersonId' => self::ME]]));
        $this->api->answer('POST', $path.'/end', 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, ['id' => 'ProofProofProofProof01', 'etag' => '"r188ab24cee6d6245c50028c0de408d32"', 'action' => 'Assign a membership.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('POST', '/api/v1/frontendReauthentications/ProofProofProofProof01/answers', 204);
        $this->api->answer('POST', $path.'/end', 200, self::membership(self::MEMBERSHIP, ['endsOn' => self::on('-1 day')]));
        $entered = ['reason' => 'The second of two.', 'endsOn' => ''];

        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();
        $this->from('/admin/memberships/'.self::MEMBERSHIP)->post('/admin/memberships/'.self::MEMBERSHIP.'/end', [...$entered, 'etag' => '"rTestTag"'])->assertRedirect('/admin/memberships/'.self::MEMBERSHIP);
        $this->post('/admin/memberships/'.self::MEMBERSHIP.'/end', $this->confirmed())
            ->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP)->assertSessionHas('admin.done', 'The membership was ended.');

        $page->assertSee('data-testid="endForm"', false)->assertSee('action="http://localhost/admin/memberships/'.self::MEMBERSHIP.'/end"', false);
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
        $reauthentication = $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body'];
        $this->assertIsArray($reauthentication);
        $this->assertSame(['endMembership', ['membershipId' => self::MEMBERSHIP]], [$reauthentication['operationId'], $reauthentication['pathParameters']]);
        $this->assertSame(['reason' => 'The second of two.'], $this->api->callsTo('POST', $path.'/end')[1]['body'], 'Left empty, the last day is not sent: it ends at once.');
    }

    public function test_a_last_day_is_sent_and_an_end_the_api_refuses_is_shown_beside_the_form_in_its_words(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->always('GET', $path, 200, self::membership(self::MEMBERSHIP, ['endsOn' => self::on('+5 days'), 'assignedWithoutCharge' => true]));
        $this->api->answer('POST', $path.'/end', 422, self::refusal('endOnlyEarlier', 'An end moves earlier, never later: this membership\'s last day is '.self::on('+5 days').'.'));

        $this->post('/admin/memberships/'.self::MEMBERSHIP.'/end', ['etag' => '"rTestTag"', 'reason' => 'Moved away.', 'endsOn' => self::on('+9 days')])->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP);
        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();

        $this->assertSame(['reason' => 'Moved away.', 'endsOn' => self::on('+9 days')], $this->api->callsTo('POST', $path.'/end')[0]['body']);
        $page->assertSee('data-code="endOnlyEarlier"', false)->assertSee('An end moves earlier, never later')->assertSee('value="'.self::on('+9 days').'"', false)->assertSee('Moved away.');
    }

    public function test_the_end_form_is_offered_for_a_paid_or_assigned_membership_this_system_keeps_that_has_not_ended_to_who_may_assign(): void
    {
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $this->api->answer('GET', $path, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('GET', $path, 200, self::membership(self::MEMBERSHIP, ['inChargeElsewhere' => true, 'assignedWithoutCharge' => true]));
        $this->api->answer('GET', $path, 200, self::membership(self::MEMBERSHIP, ['standing' => 'ended', 'endsOn' => self::on('-1 day')]));

        $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk()->assertSee('data-testid="endForm"', false)->assertSee('Ending a membership refunds nothing');
        $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk()->assertDontSee('data-testid="endForm"', false);
        $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk()->assertDontSee('data-testid="endForm"', false);
    }

    public function test_the_end_form_is_drawn_disabled_for_a_person_who_may_not_assign(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $this->api->answer('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP, ['assignedWithoutCharge' => true]));

        self::assertControlDisabled($this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk(), 'endForm');
    }

    public function test_a_membership_ended_early_shows_why_and_a_households_shows_who_pays_and_when_the_source_last_brought_it(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $this->api->answer('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP, [
            'householdId' => 'HouseHouseHouseHouse01',
            'person' => ['id' => self::THIRD, 'etag' => '"rf730ce3625a76b4dc6b9a97cf43db276"', 'name' => 'The Payer'],
            'endsOn' => self::on('-1 day'),
            'inChargeElsewhere' => true,
            'lastBroughtAt' => self::at('-6 hours'),
            'assignedWithoutCharge' => true,
            'endReason' => 'Assigned to the wrong household.',
        ]));

        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();

        $page->assertSee('Assigned to the wrong household.')->assertSee('data-testid="endReason"', false);
        $page->assertSee('Paid for by')->assertSee('The Payer')->assertSee('data-testid="household">A household</dd>', false)->assertDontSee('admin/memberships?', false);
        $page->assertSee('data-testid="lastBroughtAt"', false)->assertSee(self::shown('-6 hours'));
    }

    public function test_the_assign_form_carries_one_idempotency_key_through_the_reauthentication_and_a_sending_again(): void
    {
        $this->holding(PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER, ['displayName' => 'To Assign']));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan(self::PLAN)]));
        $this->api->answer('POST', '/api/v1/memberships', 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, ['id' => 'ProofProofProofProof01', 'etag' => '"r188ab24cee6d6245c50028c0de408d32"', 'action' => 'Assign a membership.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('POST', '/api/v1/frontendReauthentications/ProofProofProofProof01/answers', 204);
        $this->api->answer('POST', '/api/v1/memberships', 503, self::refusal('unavailable', 'The system cannot answer just now.'));
        $this->api->answer('POST', '/api/v1/memberships', 201, self::membership(self::MEMBERSHIP));

        $form = $this->get('/admin/people/'.self::OTHER.'/memberships/new')->assertOk();
        $this->assertSame(1, preg_match('/name="idempotencyKey" value="([0-9a-f]{32})"/', (string) $form->getContent(), $found), 'The form carries an idempotency key the page drew.');
        $key = $found[1] ?? '';
        $entered = ['planId' => self::PLAN, 'withoutCharge' => '1', 'reason' => 'A sponsor pays for a year.', 'endsOn' => '', 'idempotencyKey' => $key];
        $this->from('/admin/people/'.self::OTHER.'/memberships/new')->post('/admin/people/'.self::OTHER.'/memberships', $entered)->assertStatus(303);
        $this->from('/admin/people/'.self::OTHER.'/memberships/new')->post('/admin/people/'.self::OTHER.'/memberships', $this->confirmed())->assertRedirect('http://localhost/admin/people/'.self::OTHER.'/memberships/new');
        $again = $this->get('/admin/people/'.self::OTHER.'/memberships/new')->assertOk();
        $this->post('/admin/people/'.self::OTHER.'/memberships', $entered)->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP.'?from=%2Fadmin%2Fpeople%2F'.self::OTHER);
        $fresh = $this->get('/admin/people/'.self::OTHER.'/memberships/new')->assertOk();

        $again->assertSee('name="idempotencyKey" value="'.$key.'"', false);
        $fresh->assertDontSee('value="'.$key.'"', false);
        $keys = array_map(static fn (array $call): mixed => $call['headers']['Idempotency-Key'] ?? null, $this->api->callsTo('POST', '/api/v1/memberships'));
        $this->assertSame([$key, $key, $key], $keys, 'One key, from the first sending through the reauthentication to the sending again after an answer that did not arrive.');
    }

    public function test_a_membership_paid_by_the_member_is_sent_without_a_reason_or_an_end_whatever_was_typed(): void
    {
        $this->holding(PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $this->api->answer('POST', '/api/v1/memberships', 201, self::membership(self::MEMBERSHIP, ['standing' => 'pending', 'startedOn' => null]));
        $key = str_repeat('cd', 16);

        $this->post('/admin/people/'.self::OTHER.'/memberships', ['planId' => self::PLAN, 'withoutCharge' => '0', 'reason' => 'Typed, then paid chosen.', 'endsOn' => self::on('+30 days'), 'idempotencyKey' => $key])
            ->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP.'?from=%2Fadmin%2Fpeople%2F'.self::OTHER);

        $sent = $this->api->callsTo('POST', '/api/v1/memberships')[0];
        $this->assertSame(['personId' => self::OTHER, 'planId' => self::PLAN, 'withoutCharge' => false], $sent['body']);
        $this->assertSame($key, $sent['headers']['Idempotency-Key'] ?? null);
    }

    public function test_a_sponsored_membership_sends_its_reason_and_end(): void
    {
        $this->holding(PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $this->api->answer('POST', '/api/v1/memberships', 201, self::membership(self::MEMBERSHIP));
        $endsOn = self::on('+30 days');

        $this->post('/admin/people/'.self::OTHER.'/memberships', ['planId' => self::PLAN, 'withoutCharge' => '1', 'reason' => 'A sponsor pays for a month.', 'endsOn' => $endsOn, 'idempotencyKey' => str_repeat('cd', 16)])
            ->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP.'?from=%2Fadmin%2Fpeople%2F'.self::OTHER);

        $this->assertSame(['personId' => self::OTHER, 'planId' => self::PLAN, 'withoutCharge' => true, 'reason' => 'A sponsor pays for a month.', 'endsOn' => $endsOn], $this->api->callsTo('POST', '/api/v1/memberships')[0]['body']);
    }

    public function test_a_payment_choice_not_in_the_list_is_marked_and_nothing_is_sent(): void
    {
        $this->holding(PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan(self::PLAN)]));

        $this->post('/admin/people/'.self::OTHER.'/memberships', ['planId' => self::PLAN, 'reason' => 'x', 'idempotencyKey' => str_repeat('cd', 16)])
            ->assertRedirect('http://localhost/admin/people/'.self::OTHER.'/memberships/new')
            ->assertSessionHas('admin.refusal.fields.withoutCharge', 'Choose how it is paid.');
        $this->get('/admin/people/'.self::OTHER.'/memberships/new')->assertOk()->assertSee('<div class="invalid-feedback d-block" id="assign-withoutCharge-error">Choose how it is paid.</div>', false);

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/memberships'));
    }

    /**
     * Each refusal of assigning that the form shows, with a field it names where it names one.
     *
     * @return array<string, array{int, string, string, array<string, string>, string}>
     */
    public static function assignRefusals(): array
    {
        return [
            'already a member' => [409, 'alreadyMember', 'A membership already covers this person, so another cannot be assigned. End it first.', [], '0'],
            'household too large' => [409, 'stillDependedOn', 'This plan cannot cover that household.', [], '1'],
            'no price' => [503, 'priceUnavailable', 'The price cannot be worked out now, so the membership is not assigned.', [], '0'],
            'currency' => [422, 'currencyRefused', 'The plan is not priced in the currency the organization charges in.', [], '0'],
            'malformed' => [400, 'malformed', 'Some of what you entered is not right.', ['reason' => 'Give a reason for a sponsored membership.'], '1'],
        ];
    }

    /**
     * @param  array<string, string>  $fields
     */
    #[DataProvider('assignRefusals')]
    public function test_a_refusal_of_assigning_is_shown_on_the_form_in_the_apis_words_with_what_was_chosen(int $status, string $code, string $message, array $fields, string $payment): void
    {
        $this->holding(PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $this->api->always('GET', '/api/v1/people/'.self::OTHER, 200, self::person(self::OTHER));
        $this->api->always('GET', '/api/v1/plans', 200, self::page([self::plan(self::PLAN)]));
        $this->api->answer('POST', '/api/v1/memberships', $status, self::refusal($code, $message, $fields));

        $this->post('/admin/people/'.self::OTHER.'/memberships', ['planId' => self::PLAN, 'withoutCharge' => $payment, 'reason' => '', 'idempotencyKey' => str_repeat('cd', 16)])
            ->assertRedirect('http://localhost/admin/people/'.self::OTHER.'/memberships/new');
        $again = $this->get('/admin/people/'.self::OTHER.'/memberships/new')->assertOk();

        $again->assertSee('data-code="'.$code.'"', false)->assertSee($message)->assertSee('name="withoutCharge" value="'.$payment.'" required checked', false);
        foreach ($fields as $fault) {
            $again->assertSee('<div class="invalid-feedback" id="assign-reason-error">'.$fault.'</div>', false);
        }
    }

    public function test_the_person_an_assignment_is_for_is_the_one_its_address_names(): void
    {
        $this->holding(PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $this->api->answer('POST', '/api/v1/memberships', 201, self::membership(self::MEMBERSHIP));

        $this->post('/admin/people/'.self::OTHER.'/memberships', ['personId' => self::THIRD, 'planId' => self::PLAN, 'withoutCharge' => '1', 'reason' => 'Runs the open night.'])
            ->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP.'?from=%2Fadmin%2Fpeople%2F'.self::OTHER);

        $body = $this->api->callsTo('POST', '/api/v1/memberships')[0]['body'];
        $this->assertIsArray($body);
        $this->assertSame(self::OTHER, $body['personId']);
    }

    public function test_the_plans_lead_back_to_the_list_of_people_and_an_empty_list_offers_a_new_plan(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView);
        $this->api->answer('GET', '/api/v1/plans', 200, self::page([]));

        $page = $this->get('/admin/plans')->assertOk();

        $page->assertSee('<a class="mh-page-header__back" href="http://localhost/admin/people">', false)->assertDontSee('admin/memberships', false);
        $page->assertSee('data-testid="noPlans"', false)->assertSee('No plan yet.')->assertSee('<a class="btn btn-outline-primary" href="http://localhost/admin/plans/new" data-testid="newPlanEmpty">New plan</a>', false);
    }

    public function test_the_plans_offer_no_new_plan_and_no_way_back_to_who_may_do_neither(): void
    {
        $this->holding(PermissionKey::MembersPlanView);
        $this->api->answer('GET', '/api/v1/plans', 200, self::page([]));

        $page = $this->get('/admin/plans')->assertOk();

        $page->assertSee('No plan yet.')->assertDontSee('mh-page-header__back', false)->assertDontSee('admin/plans/new', false);
    }

    public function test_new_plan_is_a_page_under_the_record_head_with_back_alone_and_create(): void
    {
        $this->holding(PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit);

        $page = $this->get('/admin/plans/new')->assertOk();

        $html = (string) $page->getContent();
        $this->assertStringNotContainsString('data-mh-modal-body', $html);
        $head = InPlace::part($html, 'planHead');
        $this->assertStringContainsString('title="Back to Plans"', $head);
        $this->assertStringContainsString('href="http://localhost/admin/plans"', $head);
        $this->assertMatchesRegularExpression('#form="planForm"[^>]*data-testid="save"[^>]*>Create</button>#', $head);
        $this->assertStringNotContainsString('data-testid="discard"', $head);
        $this->assertStringNotContainsString('data-testid="more"', $head, 'A new plan\'s page has no More.');
        $this->assertMatchesRegularExpression('#<form id="planForm"[^>]*data-testid="planForm"\s+action="http://localhost/admin/plans" data-mh-page#', $html);
        $this->assertMatchesRegularExpression('/name="idempotencyKey" value="[0-9a-f]{32}"/', $html);
        $this->assertStringContainsString('<legend class="form-label">Renews</legend>', $html);
        $this->assertStringContainsString('<span>Every month</span>', $html);
        $this->assertDoesNotMatchRegularExpression('#<select[^>]*name="term"#', $html, 'The term is asked as plain choices.');
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
    }

    public function test_a_new_plan_refused_goes_back_to_its_page_with_the_refusal_and_what_was_typed(): void
    {
        $this->holding(PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit);
        $this->api->answer('POST', '/api/v1/plans', 400, self::refusal('malformed', 'Some of what was entered needs another look.', ['name' => 'Give the plan a name.']));

        $this->from('/admin/plans/new')->post('/admin/plans', [
            'name' => ' ', 'price' => ['amount' => '40', 'currency' => 'USD'], 'term' => 'yearly', 'peopleCovered' => '2', 'gracePeriodDays' => '7', 'idempotencyKey' => str_repeat('cd', 16),
        ])->assertStatus(303)->assertRedirect('http://localhost/admin/plans/new');
        $again = $this->get('/admin/plans/new')->assertOk();

        $html = (string) $again->getContent();
        $this->assertStringContainsString('data-testid="planRefused"', $html);
        $again->assertSee('Give the plan a name.')->assertSee('value="40"', false)->assertSee('value="7"', false)->assertSee('value="yearly" checked', false);
        $this->assertStringContainsString('data-mh-record-changed', InPlace::part($html, 'planHead'), 'The head starts with its changes not saved.');
    }

    public function test_a_new_plan_created_goes_to_the_plans_page_under_one_idempotency_key(): void
    {
        $this->holding(PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit);
        $this->api->answer('POST', '/api/v1/plans', 201, self::plan(self::PLAN));

        $this->from('/admin/plans/new')->post('/admin/plans', [
            'name' => 'Plan A', 'price' => ['amount' => '25', 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => '1', 'gracePeriodDays' => '14', 'idempotencyKey' => str_repeat('ef', 16),
        ])->assertRedirect('http://localhost/admin/plans/'.self::PLAN);

        $this->assertSame('The plan was created.', session(AdminFeedback::DONE));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/plans'));
        $this->assertSame(str_repeat('ef', 16), $this->api->callsTo('POST', '/api/v1/plans')[0]['headers']['Idempotency-Key'] ?? null);
    }

    public function test_new_plan_posted_by_a_person_who_may_not_make_one_sends_nothing(): void
    {
        $this->holding(PermissionKey::MembersPlanView);

        self::assertControlDisabled($this->get('/admin/plans/new')->assertOk(), 'save');
        $this->post('/admin/plans', ['name' => 'Plan A', 'price' => ['amount' => '25', 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => '1', 'gracePeriodDays' => '14'])
            ->assertRedirect('http://localhost/admin/plans/new')->assertSessionHas('admin.refusal.message', NoPermission::WORDS);

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/plans'));
    }

    public function test_a_plan_page_draws_its_fields_as_they_stand_and_the_way_to_its_people(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPersonIdentify, PermissionKey::MembersPersonListView, PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView);
        $this->api->answer('GET', '/api/v1/plans/'.self::PLAN, 200, self::plan(self::PLAN, ['term' => 'yearly', 'peopleCovered' => 3, 'publicCanBuy' => false]));

        $page = $this->get('/admin/plans/'.self::PLAN)->assertOk();

        $page->assertSee('value="25.00"', false)->assertSee('value="yearly" checked', false)->assertSee('value="3"', false);
        $page->assertSee('href="http://localhost/admin/people?planId='.self::PLAN.'"', false)->assertSee('People on this plan');
        self::assertControlDisabled($page, 'save');
    }

    public function test_ending_a_membership_early_is_an_are_you_sure_box_drawn_open_again_after_a_refusal(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->always('GET', $path, 200, self::membership(self::MEMBERSHIP, ['assignedWithoutCharge' => true]));
        $this->api->answer('POST', $path.'/end', 422, self::refusal('endOnlyEarlier', 'An end moves earlier, never later.'));

        $closed = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();
        $this->post('/admin/memberships/'.self::MEMBERSHIP.'/end', ['etag' => '"rTestTag"', 'reason' => 'Moved away.', 'endsOn' => self::on('+9 days')]);
        $open = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();

        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="endMembership" data-mh-confirm-action\s+data-testid="endForm"\s*>#', (string) $closed->getContent());
        $closed->assertSee('<summary class="dropdown-item text-danger">End membership</summary>', false)->assertSee('<button type="submit" class="btn btn-danger">End membership</button>', false);
        $this->assertStringContainsString('data-mh-confirm-action', InPlace::part((string) $closed->getContent(), 'membershipHead'), 'The box is a line of the head\'s More.');
        $this->assertMatchesRegularExpression('#data-testid="endForm"\s+open\s+data-mh-confirm-action-opens\s*>#', (string) $open->getContent());
        $open->assertSee('An end moves earlier, never later.')->assertSee('>Moved away.</textarea>', false);
    }

    public function test_a_renewal_on_hold_is_said_and_resumed_through_a_recent_reauthentication_with_the_end_beside_it(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd, PermissionKey::MoneyAccountChargeDue, PermissionKey::MoneyMembershipRenewalDelete, PermissionKey::MoneyMembershipRenewalEdit);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->always('GET', $path, 200, self::membership(self::MEMBERSHIP, ['standing' => 'lapsed', 'renewalHoldReasons' => ['termRefunded']]));
        $this->api->answer('DELETE', $path.'/renewalHold', 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, ['id' => 'ProofProofProofProof01', 'etag' => '"r188ab24cee6d6245c50028c0de408d32"', 'action' => 'Resume renewal.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('POST', '/api/v1/frontendReauthentications/ProofProofProofProof01/answers', 204);
        $this->api->answer('DELETE', $path.'/renewalHold', 200, self::membership(self::MEMBERSHIP, ['renewalHoldReasons' => []]));

        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();
        $this->from('/admin/memberships/'.self::MEMBERSHIP)->post('/admin/memberships/'.self::MEMBERSHIP.'/resumeRenewal', ['etag' => '"rTestTag"'])->assertRedirect('/admin/memberships/'.self::MEMBERSHIP);
        $this->post('/admin/memberships/'.self::MEMBERSHIP.'/resumeRenewal', $this->confirmed())
            ->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP)->assertSessionHas('admin.done', 'Renewal is back on. The next term is billed at the next billing run.');

        $page->assertSee('Renewal is on hold: the last term was refunded.')->assertSee('Resume renewal');
        $head = InPlace::part((string) $page->getContent(), 'membershipHead');
        $this->assertStringContainsString('action="http://localhost/admin/memberships/'.self::MEMBERSHIP.'/resumeRenewal"', $head, 'Resume renewal is in More.');
        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="resumeRenewal" data-mh-confirm-action="" data-testid="resumeRenewalForm">#', $head, 'Resume renewal asks first, in a box that is a line of More.');
        $this->assertStringContainsString('<summary class="dropdown-item">Resume renewal</summary>', $head, 'It is not a danger act.');
        $this->assertStringContainsString('>Resume renewal?</h2>', $head);
        $this->assertStringContainsString('This membership renews again, and the member is charged for the next term at the next billing run. You may be asked to confirm it is you.', $head);
        $this->assertStringContainsString('<button type="submit" class="btn btn-primary">Resume renewal</button>', $head);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'data-testid="endForm"'), 'The end is drawn once, in More.');
        $this->assertStringContainsString('data-testid="endForm"', $head);
        self::assertEveryFormCarriesTheToken($page);
        self::assertNothingInline($page);
        $reauthentication = $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body'];
        $this->assertIsArray($reauthentication);
        $this->assertSame(['resumeRenewal', ['membershipId' => self::MEMBERSHIP]], [$reauthentication['operationId'], $reauthentication['pathParameters']]);
        $this->assertCount(2, $this->api->callsTo('DELETE', $path.'/renewalHold'));
    }

    public function test_a_renewal_on_hold_draws_resume_disabled_for_who_may_not_run_billing_and_a_voided_term_is_said_so(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $this->api->answer('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP, ['renewalHoldReasons' => ['termVoided']]));
        $this->api->answer('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP, ['renewalHoldReasons' => ['legacySubscription']]));

        $held = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk()->assertSee('Renewal is on hold: the last term was voided.');
        self::assertControlDisabled($held, 'resumeRenewalForm');
        self::assertControlDisabled($held, 'endForm');
        $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk()->assertDontSee('data-testid="renewalHold"', false);
    }

    public function test_an_admin_cancels_a_membership_for_its_payer_through_a_recent_reauthentication_in_an_are_you_sure_box(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipCancel, PermissionKey::MembersMembershipReactivate, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MembersMembershipPlanChangeDelete, PermissionKey::MembersMembershipPlanChangeCreate);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->always('GET', $path, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('POST', $path.'/cancel', 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, ['id' => 'AgainAgainAgainAgain02', 'etag' => '"rda1812c5de940cdd6beae5f6f7055b64"', 'action' => 'Cancel membership.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('POST', '/api/v1/frontendReauthentications/AgainAgainAgainAgain02/answers', 204);
        $this->api->answer('POST', $path.'/cancel', 200, self::membership(self::MEMBERSHIP, ['endsOn' => self::on('+20 days'), 'canceledAt' => self::at('-1 minute')]));

        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();
        $this->from('/admin/memberships/'.self::MEMBERSHIP)->post('/admin/memberships/'.self::MEMBERSHIP.'/cancel', ['etag' => '"rTestTag"'])->assertRedirect('/admin/memberships/'.self::MEMBERSHIP);
        $this->post('/admin/memberships/'.self::MEMBERSHIP.'/cancel', $this->confirmed())->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP)
            ->assertSessionHas('admin.done', 'The membership is canceled. It ends on '.MembershipWords::day(self::on('+20 days')).', and it is not charged again.');

        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="cancelMembership" data-mh-confirm-action\s+data-testid="cancelForm"\s*>#', (string) $page->getContent());
        $page->assertSee('<summary class="dropdown-item text-danger">Cancel membership</summary>', false)->assertSee('Nothing is refunded')->assertSee('data-mh-modal-close>Keep membership</a>', false)
            ->assertDontSee('data-testid="keepForm"', false);
        self::assertEveryFormCarriesTheToken($page);
        $reauthentication = $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body'];
        $this->assertIsArray($reauthentication);
        $this->assertSame(['cancelMembership', ['membershipId' => self::MEMBERSHIP]], [$reauthentication['operationId'], $reauthentication['pathParameters']]);
        $this->assertCount(2, $this->api->callsTo('POST', $path.'/cancel'));
    }

    public function test_a_canceled_membership_says_when_it_ends_and_offers_to_keep_it(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipCancel, PermissionKey::MembersMembershipReactivate, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MembersMembershipPlanChangeDelete, PermissionKey::MembersMembershipPlanChangeCreate);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $canceled = self::membership(self::MEMBERSHIP, ['endsOn' => self::on('+20 days'), 'canceledAt' => self::at('-1 day')]);
        $this->api->answer('GET', $path, 200, $canceled);

        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk();

        $page->assertSee('Canceled: it ends on '.MembershipWords::day(self::on('+20 days')).', and it is not charged again.')
            ->assertSee('action="http://localhost/admin/memberships/'.self::MEMBERSHIP.'/keep" data-testid="keepForm"', false)->assertDontSee('data-testid="cancelForm"', false);
    }

    public function test_who_may_not_change_a_membership_is_drawn_cancel_and_keep_disabled(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->answer('GET', $path, 200, self::membership(self::MEMBERSHIP, ['endsOn' => self::on('+20 days'), 'canceledAt' => self::at('-1 day')]));
        $this->api->answer('GET', $path, 200, self::membership(self::MEMBERSHIP));

        $canceled = $this->get('/admin/memberships/'.self::MEMBERSHIP, InPlace::read(ShowMembership::FROM_HEAD))->assertOk()->assertSee('data-testid="canceled"', false);
        self::assertControlDisabled($canceled, 'keepForm');
        $this->assertMatchesRegularExpression('#<button type="button"[^>]*disabled[^>]*data-testid="keepForm"#', InPlace::part((string) $canceled->getContent(), 'membershipHead'), 'Keep membership is drawn disabled inside the part a press redraws.');
        self::assertControlDisabled($this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk(), 'cancelForm');
    }

    public function test_the_person_a_membership_is_answered_as_is_offered_its_four_changes_without_the_permissions(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $own = ['person' => ['id' => self::ME, 'etag' => '"rf730ce3625a76b4dc6b9a97cf43db276"', 'name' => 'Sample Viewer']];
        $change = ['id' => 'ChangeChangeChange0001', 'etag' => '"radd1e9c427741cae62753bdbc3371954"', 'membershipId' => self::MEMBERSHIP, 'fromPlan' => ['id' => self::PLAN, 'etag' => '"r38098c168531f31e44ed792be83ebceb"', 'name' => 'Sample plan'],
            'toPlan' => ['id' => 'PlanPlanPlanPlanPlan02', 'etag' => '"r61775fbb8b451e079998629624a69335"', 'name' => 'Family'], 'state' => 'scheduled', 'effectiveOn' => self::on('+21 days'),
            'invoiceId' => null, 'chargeId' => null, 'refundOrderId' => null, 'createdAt' => self::at('-1 minute')];
        $this->api->answer('GET', $path, 200, self::membership(self::MEMBERSHIP, $own));
        $this->api->answer('GET', $path, 200, self::membership(self::MEMBERSHIP, [...$own, 'pendingPlanChange' => $change]));
        $this->api->answer('GET', $path, 200, self::membership(self::MEMBERSHIP, [...$own, 'endsOn' => self::on('+20 days'), 'canceledAt' => self::at('-1 day')]));

        $open = (string) $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk()->getContent();
        $changing = (string) $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk()->getContent();
        $canceled = (string) $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk()->getContent();

        foreach (['changePlanLink' => $open, 'cancelForm' => $open, 'cancelPlanChangeForm' => $changing, 'keepForm' => $canceled] as $testid => $html) {
            $this->assertStringContainsString('data-testid="'.$testid.'"', $html, $testid);
            $this->assertDoesNotMatchRegularExpression('#<button type="button"[^>]*\sdisabled[^>]*data-testid="'.$testid.'"#', $html, $testid.' is offered to the person themselves.');
        }
    }

    public function test_the_plans_and_a_membership_draw_each_control_a_person_may_not_use_disabled(): void
    {
        $plans = [PermissionKey::MembersPlanView];
        $this->assertControlsDisabledNotLeftOut('/admin/plans', $plans, function (): void {
            $this->api->answer('GET', '/api/v1/plans', 200, self::page([self::plan(self::PLAN)]));
        });
        $this->assertControlsDisabledNotLeftOut('/admin/plans', $plans, function (): void {
            $this->api->answer('GET', '/api/v1/plans', 200, self::page([]));
        });
        $this->assertControlsDisabledNotLeftOut('/admin/plans/'.self::PLAN, $plans, function (): void {
            $this->api->answer('GET', '/api/v1/plans/'.self::PLAN, 200, self::plan(self::PLAN));
            $this->api->always('GET', '/api/v1/areas', 200, self::page([]));
        }, ['discard', 'discardItem']);
        $change = ['id' => 'ChangeChangeChange0001', 'etag' => '"radd1e9c427741cae62753bdbc3371954"', 'membershipId' => self::MEMBERSHIP, 'fromPlan' => ['id' => self::PLAN, 'etag' => '"r38098c168531f31e44ed792be83ebceb"', 'name' => 'Sample plan'],
            'toPlan' => ['id' => 'PlanPlanPlanPlanPlan02', 'etag' => '"r61775fbb8b451e079998629624a69335"', 'name' => 'Family'], 'state' => 'scheduled', 'effectiveOn' => self::on('+21 days'),
            'invoiceId' => null, 'chargeId' => null, 'refundOrderId' => null, 'createdAt' => self::at('-1 minute')];
        foreach ([['pendingPlanChange' => $change], ['endsOn' => self::on('+20 days'), 'canceledAt' => self::at('-1 day')], ['renewalHoldReasons' => ['termRefunded']]] as $fields) {
            $this->assertControlsDisabledNotLeftOut('/admin/memberships/'.self::MEMBERSHIP, [PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView], function () use ($fields): void {
                $this->api->answer('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP, $fields));
            });
        }
    }

    public function test_keeping_a_membership_sends_it_and_says_it_renews(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipCancel, PermissionKey::MembersMembershipReactivate, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MembersMembershipPlanChangeDelete, PermissionKey::MembersMembershipPlanChangeCreate);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->answer('POST', $path.'/reactivate', 200, self::membership(self::MEMBERSHIP));

        $this->post('/admin/memberships/'.self::MEMBERSHIP.'/keep', ['etag' => '"rTestTag"'])->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP)
            ->assertSessionHas('admin.done', 'The membership is kept. It renews as before.');

        $this->assertCount(1, $this->api->callsTo('POST', $path.'/reactivate'));
    }

    public function test_canceling_a_membership_acts_in_place_and_redraws_every_part_that_shows_it(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipCancel, PermissionKey::MembersMembershipReactivate, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MembersMembershipPlanChangeDelete, PermissionKey::MembersMembershipPlanChangeCreate);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $page = '/admin/memberships/'.self::MEMBERSHIP;
        $canceled = self::membership(self::MEMBERSHIP, ['endsOn' => self::on('+20 days'), 'canceledAt' => self::at('-1 minute')]);
        $this->api->answer('GET', $path, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('POST', $path.'/cancel', 200, $canceled);
        $this->api->answer('GET', $path, 200, $canceled);

        $before = (string) $this->get($page)->assertOk()->getContent();
        $this->call('POST', $page.'/cancel', ['etag' => '"rTestTag"'], [], [], InPlace::pressed(ShowMembership::FROM_HEAD, url($page)))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url($page));
        $html = (string) $this->get($page, InPlace::read(ShowMembership::FROM_HEAD))->assertOk()->getContent();

        $this->assertStringContainsString('action="http://localhost'.$page.'/cancel" data-mh-target="'.ShowMembership::FROM_HEAD.'"', InPlace::part($before, 'membershipHead'), 'The box names the parts it redraws.');
        $parts = InPlace::parts($html, ShowMembership::FROM_HEAD);
        $this->assertStringNotContainsString('data-testid="cancelForm"', $parts['membershipHead']);
        $this->assertStringContainsString('data-testid="keepForm" data-mh-target="'.ShowMembership::FROM_HEAD.'"', $parts['membershipHead'], 'Keep membership is in More.');
        $this->assertStringContainsString('data-testid="canceled"', $parts['membershipState']);
        $this->assertStringContainsString(MembershipWords::day(self::on('+20 days')), $parts['membershipSummary']);
        $this->assertStringContainsString('data-testid="membership"', $parts['membershipFacts']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The membership is canceled. It ends on '.MembershipWords::day(self::on('+20 days')).', and it is not charged again.</div>', $html);
        $this->assertCount(1, $this->api->callsTo('POST', $path.'/cancel'));
    }

    public function test_an_end_refused_in_place_is_drawn_in_its_box_opened_again_in_the_heads_more_with_what_was_typed(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersFreeMonthGrantCreate, PermissionKey::MembersFreeMonthGrantDelete, PermissionKey::MembersMembershipCreate, PermissionKey::MembersMembershipEnd);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $page = '/admin/memberships/'.self::MEMBERSHIP;
        $this->api->always('GET', $path, 200, self::membership(self::MEMBERSHIP, ['assignedWithoutCharge' => true]));
        $this->api->answer('POST', $path.'/end', 422, self::refusal('endOnlyEarlier', 'An end moves earlier, never later.'));

        $this->call('POST', $page.'/end', ['etag' => '"rTestTag"', 'reason' => 'Moved away.', 'endsOn' => self::on('+9 days')], [], [], InPlace::pressed(ShowMembership::FROM_HEAD, url($page)))->assertRedirect($page);
        $html = (string) $this->get($page, InPlace::read(ShowMembership::FROM_HEAD))->assertOk()->getContent();

        $head = InPlace::part($html, 'membershipHead');
        $this->assertMatchesRegularExpression('#data-testid="endForm"\s+open(="")?\s+data-mh-confirm-action-opens(="")?\s*>.*An end moves earlier, never later\..*>Moved away\.</textarea>#s', $head);
        $this->assertStringContainsString('data-mh-target="'.ShowMembership::FROM_HEAD.'"', $head);
        $this->assertCount(1, $this->api->callsTo('POST', $path.'/end'));
    }

    public function test_keeping_a_membership_acts_in_place(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipCancel, PermissionKey::MembersMembershipReactivate, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MembersMembershipPlanChangeDelete, PermissionKey::MembersMembershipPlanChangeCreate);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $page = '/admin/memberships/'.self::MEMBERSHIP;
        $this->api->answer('POST', $path.'/reactivate', 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('GET', $path, 200, self::membership(self::MEMBERSHIP));

        $this->call('POST', $page.'/keep', ['etag' => '"rTestTag"'], [], [], InPlace::pressed(ShowMembership::FROM_HEAD, url($page)))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url($page));
        $html = (string) $this->get($page, InPlace::read(ShowMembership::FROM_HEAD))->assertOk()->getContent();

        $parts = InPlace::parts($html, ShowMembership::FROM_HEAD);
        $this->assertStringNotContainsString('data-testid="canceled"', $parts['membershipState']);
        $this->assertStringContainsString('data-testid="cancelForm"', $parts['membershipHead']);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The membership is kept. It renews as before.</div>', $html);
        $this->assertCount(1, $this->api->callsTo('POST', $path.'/reactivate'));
    }

    public function test_resuming_renewal_acts_in_place_and_its_refusal_is_drawn_in_its_box_opened_again(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MoneyAccountChargeDue, PermissionKey::MoneyMembershipRenewalDelete, PermissionKey::MoneyMembershipRenewalEdit);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $page = '/admin/memberships/'.self::MEMBERSHIP;
        $held = self::membership(self::MEMBERSHIP, ['standing' => 'lapsed', 'renewalHoldReasons' => ['termRefunded']]);
        $this->api->answer('DELETE', $path.'/renewalHold', 400, self::refusal('malformed', 'This renewal could not be resumed. Try again in a minute.'));
        $this->api->answer('GET', $path, 200, $held);
        $this->api->answer('DELETE', $path.'/renewalHold', 200, self::membership(self::MEMBERSHIP, ['renewalHoldReasons' => []]));
        $this->api->answer('GET', $path, 200, self::membership(self::MEMBERSHIP, ['renewalHoldReasons' => []]));

        $this->call('POST', $page.'/resumeRenewal', ['etag' => '"rTestTag"'], [], [], InPlace::pressed(ShowMembership::FROM_HEAD, url($page)))->assertRedirect($page);
        $refusedPage = (string) $this->get($page, InPlace::read(ShowMembership::FROM_HEAD))->getContent();
        $refused = InPlace::part($refusedPage, 'membershipHead');
        $this->call('POST', $page.'/resumeRenewal', ['etag' => '"rTestTag"'], [], [], InPlace::pressed(ShowMembership::FROM_HEAD, url($page)))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url($page));
        $html = (string) $this->get($page, InPlace::read(ShowMembership::FROM_HEAD))->getContent();

        $this->assertMatchesRegularExpression('#data-testid="resumeRenewalForm" open="" data-mh-confirm-action-opens="">.*This renewal could not be resumed\. Try again in a minute\.#s', $refused, 'The refusal is drawn in the box, opened again.');
        $this->assertSame(1, substr_count($refusedPage, 'This renewal could not be resumed.'), 'It is said once, in the box.');
        $this->assertCount(2, $this->api->callsTo('DELETE', $path.'/renewalHold'), 'Each confirmed press is sent once.');
        $this->assertStringNotContainsString('data-testid="renewalHold"', InPlace::part($html, 'membershipState'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">Renewal is back on. The next term is billed at the next billing run.</div>', $html);
    }

    public function test_canceling_a_change_of_plan_acts_in_place(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipCancel, PermissionKey::MembersMembershipReactivate, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MembersMembershipPlanChangeDelete, PermissionKey::MembersMembershipPlanChangeCreate);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $page = '/admin/memberships/'.self::MEMBERSHIP;
        $this->api->answer('DELETE', $path.'/planChanges/ChangeChangeChange0001', 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('GET', $path, 200, self::membership(self::MEMBERSHIP));

        $this->call('POST', $page.'/planChanges/ChangeChangeChange0001/remove', ['etag' => '"rTestTag"'], [], [], InPlace::pressed(ShowMembership::FROM_HEAD, url($page)))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, url($page));
        $html = (string) $this->get($page, InPlace::read(ShowMembership::FROM_HEAD))->getContent();

        $this->assertStringNotContainsString('data-testid="planChange"', InPlace::part($html, 'membershipState'));
        $this->assertStringContainsString('data-testid="changePlanLink"', InPlace::part($html, 'membershipHead'));
        $this->assertStringContainsString('data-mh-notice data-testid="done">The plan stays Sample plan.</div>', $html);
    }

    public function test_saving_a_plan_in_place_redraws_its_head_and_form_and_a_refusal_comes_back_at_its_field_with_what_was_typed(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit);
        $path = '/api/v1/plans/'.self::PLAN;
        $page = '/admin/plans/'.self::PLAN;
        $this->api->answer('PATCH', $path, 200, self::plan(self::PLAN, ['name' => 'Renamed']));
        $this->api->answer('GET', $path, 200, self::plan(self::PLAN, ['name' => 'Renamed']));
        $this->api->answer('PATCH', $path, 409, self::refusal('stillDependedOn', 'Memberships on this plan still depend on its term.', ['term' => 'Memberships on this plan still depend on its term.']));
        $this->api->answer('GET', $path, 200, self::plan(self::PLAN, ['name' => 'Renamed']));

        $this->call('PATCH', $page, self::planForm(['name' => 'Renamed']), [], [], InPlace::pressed(ShowPlan::DETAILS, url($page)))->assertNoContent();
        $html = (string) $this->get($page, InPlace::read(ShowPlan::DETAILS))->getContent();
        $this->call('PATCH', $page, self::planForm(['name' => 'Renamed', 'term' => 'yearly'], ['name' => 'Renamed']), [], [], InPlace::pressed(ShowPlan::DETAILS, url($page)))->assertRedirect($page);
        $refused = (string) $this->get($page, InPlace::read(ShowPlan::DETAILS))->getContent();

        $parts = InPlace::parts($html, ShowPlan::DETAILS);
        $this->assertStringContainsString('Renamed', $parts['planHead']);
        $this->assertStringContainsString('data-testid="planForm"', $parts[ShowPlan::FORM_PART]);
        $this->assertStringContainsString('data-mh-notice data-testid="done">The plan was changed.</div>', $html);
        $form = InPlace::parts($refused, ShowPlan::DETAILS)[ShowPlan::FORM_PART];
        $this->assertStringContainsString('data-testid="termFault">Memberships on this plan still depend on its term.', $form);
        $this->assertStringContainsString('value="yearly" checked', $form, 'What was typed is kept.');
        $this->assertStringContainsString('data-mh-record-changed', InPlace::parts($refused, ShowPlan::DETAILS)['planHead']);
        $this->assertCount(2, $this->api->callsTo('PATCH', $path));
    }

    public function test_the_review_of_a_change_of_plan_is_a_page_of_its_own_and_new_plan_is_a_link_to_its_page(): void
    {
        $this->holding(PermissionKey::MembersPlanView, PermissionKey::MembersPlanCreate, PermissionKey::MembersPlanEdit);
        $this->api->answer('GET', '/api/v1/plans', 200, self::page([self::plan(self::PLAN)]));

        $list = (string) $this->get('/admin/plans')->assertOk()->getContent();

        $this->assertStringContainsString('href="http://localhost/admin/plans/new" data-testid="newPlan"', $list);
        $this->assertMatchesRegularExpression('#data-testid="confirmPlanForm" data-mh-page>#', (string) file_get_contents(resource_path('views/admin/memberships/reviewPlanChange.blade.php')));
    }

    /**
     * The change form as the plan page draws it for the sample plan, with what was typed in place of some
     * fields, and the drawn values and the plan's version tag it carries.
     *
     * @param  array<string, mixed>  $typed  Fields typed in place of what the page drew.
     * @param  array<string, string>  $drawnInstead  Drawn values in place of the sample plan's.
     * @return array<string, mixed>
     */
    private static function planForm(array $typed, array $drawnInstead = []): array
    {
        $drawn = [
            'name' => 'Sample plan', 'price' => ['amount' => '25.00', 'currency' => 'USD'], 'term' => 'monthly', 'peopleCovered' => '1',
            'gracePeriodDays' => '14', 'needsApproval' => '1', 'publicCanBuy' => '1', ...$drawnInstead,
        ];
        $form = ['etag' => self::PLAN_TAG, 'name' => $drawn['name'], 'price' => $drawn['price'], 'term' => $drawn['term'], 'peopleCovered' => $drawn['peopleCovered'], 'gracePeriodDays' => $drawn['gracePeriodDays']];
        foreach (['needsApproval', 'publicCanBuy'] as $flag) {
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
        $state = session(Reauthentications::DIALOG_KEY.'.state');
        $this->assertIsString($state, 'The dialog was drawn.');

        return [Reauthentications::STATE_FIELD => $state, Reauthentications::WAY_FIELD => 'authenticatorCode', Reauthentications::ANSWER_FIELD => '123456'];
    }
}
