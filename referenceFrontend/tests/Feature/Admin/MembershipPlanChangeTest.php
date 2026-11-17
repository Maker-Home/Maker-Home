<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\MembershipWords;

/**
 * An admin changes a member's plan for them (docs/design.md MEM-7, PAY-39, PAY-41), with the client faked: the
 * membership's page offers Change plan to whoever may change memberships; the plans, every plan, the one it is
 * on left out; the review of a move up with what the payer is charged today; the review of a move down with its
 * two ways, the chosen one sent with its day; Confirm through a recent reauthentication, sent once with its key;
 * a change scheduled, with Cancel change.
 */
final class MembershipPlanChangeTest extends AdminTestCase
{
    /** The membership. */
    private const string MEMBERSHIP = 'MemberMemberMember0001';

    /** The plan it would move to. */
    private const string FAMILY = 'PlanPlanPlanPlanPlan02';

    /**
     * A change of plan, as the API answers it.
     *
     * @param  string  $state  Where it stands.
     * @return array<string, mixed>
     */
    private static function change(string $state): array
    {
        return ['id' => 'ChangeChangeChange0001', 'membershipId' => self::MEMBERSHIP, 'fromPlan' => ['id' => 'PlanPlanPlanPlanPlan01', 'name' => 'Sample plan'],
            'toPlan' => ['id' => self::FAMILY, 'name' => 'Family'], 'state' => $state, 'effectiveOn' => self::on('+21 days'),
            'invoiceId' => $state === 'pending' ? 'InvoiceInvoiceInvoic01' : null, 'chargeId' => $state === 'pending' ? 'ChargeChargeCharge0001' : null, 'refundOrderId' => null, 'createdAt' => self::at('-1 minute')];
    }

    public function test_the_membership_s_page_offers_change_plan_and_the_plans_are_every_plan_but_the_one_it_is_on(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersMembershipChange);
        $this->api->always('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('GET', '/api/v1/plans', 200, self::page([self::plan('PlanPlanPlanPlanPlan01'), self::plan(self::FAMILY, ['name' => 'Family', 'price' => ['amount' => 4000, 'currency' => 'USD'], 'publicCanBuy' => false])]));

        $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk()->assertSee('href="http://localhost/admin/memberships/'.self::MEMBERSHIP.'/plan" data-testid="changePlanLink">Change plan</a>', false);
        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP.'/plan')->assertOk();

        $page->assertSeeInOrder(['Family', '$40.00 a month', 'Upgrade'])->assertSee('href="http://localhost/admin/memberships/'.self::MEMBERSHIP.'/plan/'.self::FAMILY.'"', false)
            ->assertDontSee('/plan/PlanPlanPlanPlanPlan01"', false);
    }

    public function test_who_may_not_change_a_membership_is_not_offered_change_plan(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $this->api->answer('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP));

        $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk()->assertDontSee('data-testid="changePlanLink"', false);
    }

    public function test_confirming_through_a_recent_reauthentication_sends_the_change_once_and_says_the_card_is_charged(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersMembershipChange);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->always('GET', $path, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('POST', $path.'/planChanges', 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, ['id' => 'AgainAgainAgainAgain02', 'action' => 'Change plan.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('POST', '/api/v1/frontendReauthentications/AgainAgainAgainAgain02/answers', 204);
        $this->api->answer('POST', $path.'/planChanges', 202, self::change('pending'));
        $send = ['idempotencyKey' => str_repeat('ef', 16), 'planId' => self::FAMILY, 'effectiveOn' => self::on('+0 days')];
        $review = '/admin/memberships/'.self::MEMBERSHIP.'/plan/'.self::FAMILY;

        $this->from($review)->post('/admin/memberships/'.self::MEMBERSHIP.'/planChanges', $send)->assertRedirect($review);
        $this->post('/admin/memberships/'.self::MEMBERSHIP.'/planChanges', [...$send, ...$this->confirmed()])->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP)
            ->assertSessionHas('admin.done', 'The payer\'s card is being charged. The plan changes to Family as soon as the payment goes through.');

        $calls = $this->api->callsTo('POST', $path.'/planChanges');
        $this->assertCount(2, $calls);
        $this->assertSame(['planId' => self::FAMILY, 'effectiveOn' => self::on('+0 days')], $calls[1]['body']);
        $this->assertSame(str_repeat('ef', 16), $calls[1]['headers']['Idempotency-Key']);
        $reauthentication = $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body'];
        $this->assertIsArray($reauthentication);
        $this->assertSame(['changeMembershipPlan', ['membershipId' => self::MEMBERSHIP]], [$reauthentication['operationId'], $reauthentication['pathParameters']]);
    }

    public function test_the_review_shows_what_the_payer_is_charged_today(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersMembershipChange);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];
        $line = static fn (string $type, string $words, int $amount): array => ['type' => $type, 'forId' => self::MEMBERSHIP, 'words' => $words, 'listPrice' => $money($amount), 'adjustments' => [], 'beforeTax' => $money($amount), 'taxes' => [], 'total' => $money($amount)];
        $this->api->answer('GET', $path, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('POST', $path.'/planChangePreviews', 200, ['fromPlan' => ['id' => 'PlanPlanPlanPlanPlan01', 'name' => 'Sample plan'], 'toPlan' => ['id' => self::FAMILY, 'name' => 'Family'], 'direction' => 'up',
            'takesEffect' => 'now', 'effectiveOn' => self::on('+0 days'), 'price' => ['lines' => [$line('planChangeCredit', 'Unused days of Sample plan', -1667), $line('planChangeCharge', 'Family', 2467)], 'beforeTax' => $money(800), 'tax' => $money(0), 'total' => $money(800)],
            'atTermEnd' => null, 'now' => null, 'renewalOn' => self::on('+21 days'), 'renewalPrice' => $money(4000)]);

        $this->get('/admin/memberships/'.self::MEMBERSHIP.'/plan/'.self::FAMILY)->assertOk()
            ->assertSeeInOrder(['Sample plan to Family', 'The payer is charged $8.00 today.', 'Unused days of Sample plan', '-$16.67', 'Family', '$24.67', 'The next renewal is on '.MembershipWords::day(self::on('+21 days')), 'Confirm'])
            ->assertDontSee('name="takesEffect"', false);
    }

    public function test_the_review_of_a_move_down_offers_its_two_ways_and_sends_the_one_chosen_with_its_day(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersMembershipChange);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];
        $line = static fn (string $type, string $words, int $amount): array => ['type' => $type, 'forId' => self::MEMBERSHIP, 'words' => $words, 'listPrice' => $money($amount), 'adjustments' => [], 'beforeTax' => $money($amount), 'taxes' => [], 'total' => $money($amount)];
        $this->api->always('GET', $path, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('POST', $path.'/planChangePreviews', 200, ['fromPlan' => ['id' => 'PlanPlanPlanPlanPlan01', 'name' => 'Sample plan'], 'toPlan' => ['id' => self::FAMILY, 'name' => 'Regular'], 'direction' => 'down',
            'takesEffect' => null, 'effectiveOn' => self::on('+0 days'), 'price' => ['lines' => [$line('planChangeCredit', 'Unused days of Sample plan', -1667), $line('planChangeCharge', 'Regular', 1000)], 'beforeTax' => $money(-667), 'tax' => $money(0), 'total' => $money(-667)],
            'atTermEnd' => self::on('+21 days'), 'now' => ['amount' => $money(667), 'refundTo' => 'credit', 'refundAmount' => $money(0)], 'renewalOn' => self::on('+21 days'), 'renewalPrice' => $money(1500)]);
        $this->api->answer('POST', $path.'/planChanges', 202, ['state' => 'scheduled', 'toPlan' => ['id' => self::FAMILY, 'name' => 'Regular']] + self::change('scheduled'));
        $this->api->answer('POST', $path.'/planChanges', 202, ['state' => 'applied', 'toPlan' => ['id' => self::FAMILY, 'name' => 'Regular']] + self::change('applied'));

        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP.'/plan/'.self::FAMILY)->assertOk();

        $page->assertSeeInOrder(['Sample plan to Regular', 'Unused days of Sample plan', '-$16.67', 'At the end of the paid term ('.MembershipWords::day(self::on('+21 days')).'), no refund', 'Now, with $6.67 left as credit on the account', 'Confirm'])
            ->assertDontSee('The payer is charged');
        $send = ['idempotencyKey' => str_repeat('ab', 16), 'planId' => self::FAMILY, 'effectiveOn' => self::on('+0 days'), 'atTermEnd' => self::on('+21 days')];
        $this->post('/admin/memberships/'.self::MEMBERSHIP.'/planChanges', [...$send, 'takesEffect' => 'termEnd'])->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP)
            ->assertSessionHas('admin.done', 'The plan changes to Regular on '.MembershipWords::day(self::on('+21 days')).'. Nothing is charged today.');
        $this->post('/admin/memberships/'.self::MEMBERSHIP.'/planChanges', [...$send, 'idempotencyKey' => str_repeat('cd', 16), 'takesEffect' => 'now'])->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP)
            ->assertSessionHas('admin.done', 'The plan is now Regular.');
        $calls = $this->api->callsTo('POST', $path.'/planChanges');
        $this->assertSame(['planId' => self::FAMILY, 'effectiveOn' => self::on('+21 days'), 'takesEffect' => 'termEnd'], $calls[0]['body']);
        $this->assertSame(['planId' => self::FAMILY, 'effectiveOn' => self::on('+0 days'), 'takesEffect' => 'now'], $calls[1]['body']);
    }

    public function test_a_scheduled_change_says_its_day_and_cancel_change_removes_it(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersMembershipChange);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->answer('GET', $path, 200, self::membership(self::MEMBERSHIP, ['pendingPlanChange' => self::change('scheduled')]));
        $this->api->answer('DELETE', $path.'/planChanges/ChangeChangeChange0001', 200, self::membership(self::MEMBERSHIP));

        $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk()->assertSee('The plan changes to Family on '.MembershipWords::day(self::on('+21 days')).'.')
            ->assertSee('action="http://localhost/admin/memberships/'.self::MEMBERSHIP.'/planChanges/ChangeChangeChange0001/remove" data-testid="cancelPlanChangeForm"', false)->assertSee('Cancel change</button>', false)->assertDontSee('data-testid="changePlanLink"', false);
        $this->post('/admin/memberships/'.self::MEMBERSHIP.'/planChanges/ChangeChangeChange0001/remove')->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP)
            ->assertSessionHas('admin.done', 'The plan stays Sample plan.');
        $this->assertCount(1, $this->api->callsTo('DELETE', $path.'/planChanges/ChangeChangeChange0001'));
    }

    /**
     * What the dialog that confirms it is you sends with its one answer.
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
