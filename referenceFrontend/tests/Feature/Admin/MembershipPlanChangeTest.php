<?php

declare(strict_types=1);

namespace Tests\Feature\Admin;

use App\ApiClient\PermissionKey;
use App\Services\Admin\Reauthentications;
use App\Support\Admin\MembershipWords;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;

/**
 * An admin changes a member's plan for them (docs/design.md MEM-7, PAY-39, PAY-41), with the client faked: the
 * membership's page offers Change plan to whoever may change memberships; the plans, every plan, the one it is
 * on left out; the review of a move up with what the payer is charged today; the review of a move down with its
 * two ways, the chosen one sent with its day and the refund the review showed, each way back to the payment
 * method or as credit worded as the preview answers it, the way that refunds disabled for an admin who may not
 * refund payments, a move made now with a refund led to the refund's page, and a refund that has moved drawn
 * again in the API's words; a change the API holds for the end of a free term, with its day, nothing due and no
 * line; Confirm through a recent reauthentication, sent once with its key;
 * a change scheduled, with Cancel change.
 */
final class MembershipPlanChangeTest extends AdminTestCase
{
    /** The membership. */
    private const string MEMBERSHIP = 'MemberMemberMember0001';

    /** The plan it would move to. */
    private const string FAMILY = 'PlanPlanPlanPlanPlan02';

    /** The review of a move to that plan. */
    private const string REVIEW = '/admin/memberships/'.self::MEMBERSHIP.'/plan/'.self::FAMILY;

    /** Where Confirm sends a change. */
    private const string CHANGES = '/admin/memberships/'.self::MEMBERSHIP.'/planChanges';

    /**
     * A change of plan, as the API answers it.
     *
     * @param  string  $state  Where it stands.
     * @return array<string, mixed>
     */
    private static function change(string $state): array
    {
        return ['id' => 'ChangeChangeChange0001', 'etag' => '"r9ae3564bc1201018432eb70c58286ac4"', 'membershipId' => self::MEMBERSHIP, 'fromPlan' => ['id' => 'PlanPlanPlanPlanPlan01', 'etag' => '"r37f60e53a7197eb3f71892b71d0f10b7"', 'name' => 'Sample plan'],
            'toPlan' => ['id' => self::FAMILY, 'etag' => '"r8d3e41137d03e057c83321c05a6ed8ff"', 'name' => 'Family'], 'state' => $state, 'effectiveOn' => self::on('+21 days'),
            'invoiceId' => $state === 'pending' ? 'InvoiceInvoiceInvoic01' : null, 'chargeId' => $state === 'pending' ? 'ChargeChargeCharge0001' : null, 'refundOrderId' => null, 'createdAt' => self::at('-1 minute')];
    }

    /**
     * The preview of a move down to Regular, which gives back what made now, and where.
     *
     * @param  int  $back  What a move made now gives back in all, in minor units.
     * @param  string  $refundTo  Where it goes: `paymentMethod` or `credit`.
     * @param  int  $refund  What of it goes back to the payment method that paid.
     * @return array<string, mixed>
     */
    private static function down(int $back, string $refundTo, int $refund): array
    {
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];
        $line = static fn (string $type, string $words, int $amount): array => ['type' => $type, 'forId' => self::MEMBERSHIP, 'words' => $words, 'listPrice' => $money($amount), 'adjustments' => [], 'beforeTax' => $money($amount), 'taxes' => [], 'total' => $money($amount)];

        return ['fromPlan' => ['id' => 'PlanPlanPlanPlanPlan01', 'etag' => '"r37f60e53a7197eb3f71892b71d0f10b7"', 'name' => 'Sample plan'], 'toPlan' => ['id' => self::FAMILY, 'etag' => '"r8d3e41137d03e057c83321c05a6ed8ff"', 'name' => 'Regular'], 'direction' => 'down',
            'takesEffect' => null, 'effectiveOn' => self::on('+0 days'), 'price' => ['lines' => [$line('planChangeCredit', 'Unused days of Sample plan', -1667), $line('planChangeCharge', 'Regular', 1667 - $back)], 'beforeTax' => $money(-$back), 'tax' => $money(0), 'total' => $money(-$back)],
            'atTermEnd' => self::on('+21 days'), 'now' => ['amount' => $money($back), 'refundTo' => $refundTo, 'refundAmount' => $money($refund)], 'renewalOn' => self::on('+21 days'), 'renewalPrice' => $money(1500),
            'creditApplied' => $money(0), 'amountDue' => $money(0)];
    }

    /**
     * A change to Regular, as the API answers it.
     *
     * @param  string  $state  Where it stands.
     * @return array<string, mixed>
     */
    private static function regular(string $state): array
    {
        return ['state' => $state, 'toPlan' => ['id' => self::FAMILY, 'etag' => '"r8d3e41137d03e057c83321c05a6ed8ff"', 'name' => 'Regular']] + self::change($state);
    }

    public function test_the_membership_s_page_offers_change_plan_and_the_plans_are_every_plan_but_the_one_it_is_on(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipCancel, PermissionKey::MembersMembershipReactivate, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MembersMembershipPlanChangeDelete, PermissionKey::MembersMembershipPlanChangeCreate);
        $this->api->always('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('GET', '/api/v1/plans', 200, self::page([self::plan('PlanPlanPlanPlanPlan01'), self::plan(self::FAMILY, ['name' => 'Family', 'price' => ['amount' => 4000, 'currency' => 'USD'], 'publicCanBuy' => false])]));

        $this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk()->assertSee('href="http://localhost/admin/memberships/'.self::MEMBERSHIP.'/plan" data-testid="changePlanLink">Switch plan</a>', false);
        $page = $this->get('/admin/memberships/'.self::MEMBERSHIP.'/plan')->assertOk();

        $page->assertSeeInOrder(['Family', '$40.00 a month', 'Upgrade'])->assertSee('href="http://localhost/admin/memberships/'.self::MEMBERSHIP.'/plan/'.self::FAMILY.'"', false)
            ->assertDontSee('/plan/PlanPlanPlanPlanPlan01"', false);
    }

    public function test_who_may_not_change_a_membership_is_drawn_change_plan_disabled(): void
    {
        $this->holding(PermissionKey::MembersMembershipView);
        $this->api->answer('GET', '/api/v1/memberships/'.self::MEMBERSHIP, 200, self::membership(self::MEMBERSHIP));

        self::assertControlDisabled($this->get('/admin/memberships/'.self::MEMBERSHIP)->assertOk(), 'changePlanLink');
    }

    public function test_confirming_through_a_recent_reauthentication_sends_the_change_once_and_says_the_card_is_charged(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipCancel, PermissionKey::MembersMembershipReactivate, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MembersMembershipPlanChangeDelete, PermissionKey::MembersMembershipPlanChangeCreate);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->always('GET', $path, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('POST', $path.'/planChanges', 403, self::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, ['id' => 'AgainAgainAgainAgain02', 'etag' => '"ra6dd72309f2bb865c3b205547aa52973"', 'action' => 'Change plan.', 'records' => [], 'ways' => ['authenticatorCode'], 'passwordInUse' => false, 'passkeyOptions' => null, 'elsewhere' => false, 'expiresAt' => self::at('+10 minutes')]);
        $this->api->answer('POST', '/api/v1/frontendReauthentications/AgainAgainAgainAgain02/answers', 204);
        $this->api->answer('POST', $path.'/planChanges', 202, self::change('pending'));
        $send = ['idempotencyKey' => str_repeat('ef', 16), 'planId' => self::FAMILY, 'effectiveOn' => self::on('+0 days'), 'shownTotal' => '800 USD'];
        $review = '/admin/memberships/'.self::MEMBERSHIP.'/plan/'.self::FAMILY;

        $this->from($review)->post('/admin/memberships/'.self::MEMBERSHIP.'/planChanges', [...$send, 'etag' => '"rTestTag"'])->assertRedirect($review);
        $this->post('/admin/memberships/'.self::MEMBERSHIP.'/planChanges', ['etag' => '"rTestTag"', ...$send, ...$this->confirmed()])->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP)
            ->assertSessionHas('admin.done', 'The payer\'s card is being charged. The plan changes to Family as soon as the payment goes through.');

        $calls = $this->api->callsTo('POST', $path.'/planChanges');
        $this->assertCount(2, $calls);
        $this->assertSame(['planId' => self::FAMILY, 'effectiveOn' => self::on('+0 days'), 'expectedTotal' => ['amount' => 800, 'currency' => 'USD']], $calls[1]['body']);
        $this->assertSame(str_repeat('ef', 16), $calls[1]['headers']['Idempotency-Key']);
        $reauthentication = $this->api->callsTo('POST', '/api/v1/frontendReauthentications')[0]['body'];
        $this->assertIsArray($reauthentication);
        $this->assertSame(['changeMembershipPlan', ['membershipId' => self::MEMBERSHIP]], [$reauthentication['operationId'], $reauthentication['pathParameters']]);
    }

    public function test_the_review_shows_what_the_payer_is_charged_today(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipCancel, PermissionKey::MembersMembershipReactivate, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MembersMembershipPlanChangeDelete, PermissionKey::MembersMembershipPlanChangeCreate);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];
        $line = static fn (string $type, string $words, int $amount): array => ['type' => $type, 'forId' => self::MEMBERSHIP, 'words' => $words, 'listPrice' => $money($amount), 'adjustments' => [], 'beforeTax' => $money($amount), 'taxes' => [], 'total' => $money($amount)];
        $this->api->answer('GET', $path, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('POST', $path.'/planChanges/preview', 200, ['fromPlan' => ['id' => 'PlanPlanPlanPlanPlan01', 'etag' => '"r37f60e53a7197eb3f71892b71d0f10b7"', 'name' => 'Sample plan'], 'toPlan' => ['id' => self::FAMILY, 'etag' => '"r8d3e41137d03e057c83321c05a6ed8ff"', 'name' => 'Family'], 'direction' => 'up',
            'takesEffect' => 'now', 'effectiveOn' => self::on('+0 days'), 'price' => ['lines' => [$line('planChangeCredit', 'Unused days of Sample plan', -1667), $line('planChangeCharge', 'Family', 2467)], 'beforeTax' => $money(800), 'tax' => $money(0), 'total' => $money(800)],
            'atTermEnd' => null, 'now' => null, 'renewalOn' => self::on('+21 days'), 'renewalPrice' => $money(4000), 'creditApplied' => $money(0), 'amountDue' => $money(800)]);

        $this->get('/admin/memberships/'.self::MEMBERSHIP.'/plan/'.self::FAMILY)->assertOk()
            ->assertSeeInOrder(['Sample plan to Family', 'The payer is charged $8.00 today.', 'Unused days of Sample plan', '-$16.67', 'Family', '$24.67', 'The next renewal is on '.MembershipWords::day(self::on('+21 days')), 'Confirm'])
            ->assertDontSee('name="takesEffect"', false);
    }

    public function test_the_review_with_the_payers_credit_shows_it_below_the_total_and_confirm_carries_what_is_due(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipCancel, PermissionKey::MembersMembershipReactivate, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MembersMembershipPlanChangeDelete, PermissionKey::MembersMembershipPlanChangeCreate);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];
        $line = static fn (string $type, string $words, int $amount): array => ['type' => $type, 'forId' => self::MEMBERSHIP, 'words' => $words, 'listPrice' => $money($amount), 'adjustments' => [], 'beforeTax' => $money($amount), 'taxes' => [], 'total' => $money($amount)];
        $this->api->answer('GET', $path, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('POST', $path.'/planChanges/preview', 200, ['fromPlan' => ['id' => 'PlanPlanPlanPlanPlan01', 'etag' => '"r37f60e53a7197eb3f71892b71d0f10b7"', 'name' => 'Sample plan'], 'toPlan' => ['id' => self::FAMILY, 'etag' => '"r8d3e41137d03e057c83321c05a6ed8ff"', 'name' => 'Family'], 'direction' => 'up',
            'takesEffect' => 'now', 'effectiveOn' => self::on('+0 days'), 'price' => ['lines' => [$line('planChangeCredit', 'Unused days of Sample plan', -1667), $line('planChangeCharge', 'Family', 2467)], 'beforeTax' => $money(800), 'tax' => $money(0), 'total' => $money(800)],
            'atTermEnd' => null, 'now' => null, 'renewalOn' => self::on('+21 days'), 'renewalPrice' => $money(4000), 'creditApplied' => $money(300), 'amountDue' => $money(500)]);

        $this->get('/admin/memberships/'.self::MEMBERSHIP.'/plan/'.self::FAMILY)->assertOk()
            ->assertSeeInOrder(['The payer is charged $5.00 today.', 'Total, tax included', '$8.00', 'Credit', '−$3.00', 'You pay', '$5.00', 'name="shownTotal" value="500 USD"'], false);
    }

    public function test_the_review_of_a_move_down_offers_its_two_ways_and_sends_the_one_chosen_with_its_day(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipCancel, PermissionKey::MembersMembershipReactivate, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MembersMembershipPlanChangeDelete, PermissionKey::MembersMembershipPlanChangeCreate);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->always('GET', $path, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('POST', $path.'/planChanges/preview', 200, self::down(667, 'credit', 0));
        $this->api->answer('POST', $path.'/planChanges', 202, self::regular('scheduled'));
        $this->api->answer('POST', $path.'/planChanges', 202, self::regular('applied'));

        $page = $this->get(self::REVIEW)->assertOk();

        $page->assertSeeInOrder(['Sample plan to Regular', 'Unused days of Sample plan', '-$16.67', 'At the end of the paid term ('.MembershipWords::day(self::on('+21 days')).'), no refund', 'Now, with $6.67 left as the payer&#039;s credit', 'Confirm'], false)
            ->assertDontSee('The payer is charged');
        $send = ['idempotencyKey' => str_repeat('ab', 16), 'planId' => self::FAMILY, 'effectiveOn' => self::on('+0 days'), 'atTermEnd' => self::on('+21 days'), 'shownTotal' => '0 USD', 'refundAmount' => '0', 'refundCurrency' => 'USD'];
        $this->post(self::CHANGES, ['etag' => '"rTestTag"', ...$send, 'takesEffect' => 'termEnd'])->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP)
            ->assertSessionHas('admin.done', 'The plan changes to Regular on '.MembershipWords::day(self::on('+21 days')).'. Nothing is charged today.');
        $this->post(self::CHANGES, ['etag' => '"rTestTag"', ...$send, 'idempotencyKey' => str_repeat('cd', 16), 'takesEffect' => 'now'])->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP)
            ->assertSessionHas('admin.done', 'The plan is now Regular.');
        $calls = $this->api->callsTo('POST', $path.'/planChanges');
        $this->assertSame(['planId' => self::FAMILY, 'effectiveOn' => self::on('+21 days'), 'expectedTotal' => ['amount' => 0, 'currency' => 'USD'], 'takesEffect' => 'termEnd'], $calls[0]['body']);
        $this->assertSame(['planId' => self::FAMILY, 'effectiveOn' => self::on('+0 days'), 'expectedTotal' => ['amount' => 0, 'currency' => 'USD'], 'takesEffect' => 'now', 'refundAmount' => ['amount' => 0, 'currency' => 'USD']], $calls[1]['body']);
    }

    public function test_a_move_down_the_api_holds_for_the_end_of_a_free_term_says_its_day_and_nothing_due_with_no_line_and_is_sent_for_that_day(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipCancel, PermissionKey::MembersMembershipReactivate, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MembersMembershipPlanChangeDelete, PermissionKey::MembersMembershipPlanChangeCreate);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $money = static fn (int $amount): array => ['amount' => $amount, 'currency' => 'USD'];
        $this->api->always('GET', $path, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('POST', $path.'/planChanges/preview', 200, ['takesEffect' => 'termEnd', 'effectiveOn' => self::on('+21 days'), 'price' => ['lines' => [], 'beforeTax' => $money(0), 'tax' => $money(0), 'total' => $money(0)], 'now' => null] + self::down(667, 'credit', 0));
        $this->api->answer('POST', $path.'/planChanges', 202, self::regular('scheduled'));

        $page = $this->get(self::REVIEW)->assertOk();

        $page->assertSeeInOrder(['Sample plan to Regular', 'The change takes effect on '.MembershipWords::day(self::on('+21 days')).'. Nothing is due now.', 'Confirm'])
            ->assertDontSee('data-testid="reviewLines"', false)->assertDontSee('Total, tax included')->assertDontSee('$')->assertDontSee('data-testid="reviewWays"', false)
            ->assertSee('name="takesEffect" value="termEnd"', false)->assertSee('name="shownTotal" value="0 USD"', false);
        $this->post(self::CHANGES, ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('ab', 16), 'planId' => self::FAMILY, 'effectiveOn' => self::on('+21 days'), 'atTermEnd' => self::on('+21 days'), 'shownTotal' => '0 USD', 'takesEffect' => 'termEnd'])
            ->assertRedirect('http://localhost/admin/memberships/'.self::MEMBERSHIP);
        $this->assertSame(['planId' => self::FAMILY, 'effectiveOn' => self::on('+21 days'), 'expectedTotal' => ['amount' => 0, 'currency' => 'USD'], 'takesEffect' => 'termEnd'], $this->api->callsTo('POST', $path.'/planChanges')[0]['body']);
    }

    /**
     * Each way a move down made now can give the difference back, as the preview answers it, and what the review says of it.
     *
     * @return array<string, array{string, int, string, string}>
     */
    public static function waysBack(): array
    {
        return [
            'all to the payment method' => ['paymentMethod', 1000, 'Now, with a refund of $10.00 to the payment method that paid', 'If the refund fails, the amount stays as the payer&#039;s credit.'],
            'part to the payment method' => ['paymentMethod', 600, 'Now, with a refund of $6.00 to the payment method that paid and $4.00 left as the payer&#039;s credit', 'If the refund fails, the amount stays as the payer&#039;s credit.'],
            'all as credit' => ['credit', 0, 'Now, with $10.00 left as the payer&#039;s credit', 'The payment for this term cannot be refunded to a payment method. You can pay the credit out with Pay out credit.'],
        ];
    }

    #[DataProvider('waysBack')]
    public function test_the_way_now_says_what_goes_back_to_the_payment_method_and_what_stays_as_credit(string $refundTo, int $refund, string $way, string $under): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipCancel, PermissionKey::MembersMembershipReactivate, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MembersMembershipPlanChangeDelete, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MoneyRefundOrderCreate, PermissionKey::MoneyPaymentEdit, PermissionKey::MoneyRefundCreate, PermissionKey::MoneyRefundOrderConfirm, PermissionKey::MoneyRefundOrderSettle);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->answer('GET', $path, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('POST', $path.'/planChanges/preview', 200, self::down(1000, $refundTo, $refund));

        $page = $this->get(self::REVIEW)->assertOk();

        $page->assertSeeInOrder([$way.'</span>', $under], false)->assertDontSee('value="now" disabled', false)
            ->assertSee('name="refundAmount" value="'.$refund.'"', false)->assertSee('name="refundCurrency" value="USD"', false);
    }

    public function test_an_admin_who_may_not_refund_payments_cannot_choose_a_way_that_refunds(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipCancel, PermissionKey::MembersMembershipReactivate, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MembersMembershipPlanChangeDelete, PermissionKey::MembersMembershipPlanChangeCreate);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->always('GET', $path, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('POST', $path.'/planChanges/preview', 200, self::down(1000, 'paymentMethod', 1000));
        $this->api->answer('POST', $path.'/planChanges/preview', 200, self::down(1000, 'credit', 0));

        $this->get(self::REVIEW)->assertOk()->assertSee('value="now" disabled', false)->assertSee('You do not have permission to refund payments.')
            ->assertDontSee('If the refund fails');
        $this->get(self::REVIEW)->assertOk()->assertDontSee('value="now" disabled', false)->assertDontSee('You do not have permission to refund payments.');
    }

    public function test_a_move_down_made_now_sends_the_refund_shown_and_goes_to_the_refund_s_page(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipCancel, PermissionKey::MembersMembershipReactivate, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MembersMembershipPlanChangeDelete, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MoneyRefundOrderCreate, PermissionKey::MoneyPaymentEdit, PermissionKey::MoneyRefundCreate, PermissionKey::MoneyRefundOrderConfirm, PermissionKey::MoneyRefundOrderSettle);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->answer('POST', $path.'/planChanges', 202, ['refundOrderId' => 'RefundRefundRefund0001'] + self::regular('applied'));
        $send = ['idempotencyKey' => str_repeat('ab', 16), 'planId' => self::FAMILY, 'effectiveOn' => self::on('+0 days'), 'atTermEnd' => self::on('+21 days'), 'shownTotal' => '0 USD', 'takesEffect' => 'now', 'refundAmount' => '600', 'refundCurrency' => 'USD'];

        $pressed = $this->post(self::CHANGES, [...$send, 'etag' => '"rTestTag"'])->assertRedirect('http://localhost/admin/refundOrders/RefundRefundRefund0001?from='.rawurlencode('/admin/memberships/'.self::MEMBERSHIP))
            ->assertSessionHas('admin.done', 'The plan changed to Regular today. The payment company is refunding the difference, and this page says when it has.');
        $this->api->answer('GET', '/api/v1/refundOrders/RefundRefundRefund0001', 200, M::refundOrder('order'));
        $this->api->answer('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));
        $this->withHeader('referer', 'http://localhost/admin/memberships/'.self::MEMBERSHIP.'/plan/'.self::FAMILY)->get((string) $pressed->headers->get('Location'))->assertOk()
            ->assertSee('The plan changed to Regular today. The payment company is refunding the difference, and this page says when it has.')
            ->assertSee('href="/admin/memberships/'.self::MEMBERSHIP.'" title="Back to the page you came from"', false);

        $this->assertSame(['planId' => self::FAMILY, 'effectiveOn' => self::on('+0 days'), 'expectedTotal' => ['amount' => 0, 'currency' => 'USD'], 'takesEffect' => 'now', 'refundAmount' => ['amount' => 600, 'currency' => 'USD']], $this->api->callsTo('POST', $path.'/planChanges')[0]['body']);
    }

    public function test_a_refund_that_has_moved_draws_the_review_again_with_the_new_figure_in_the_api_s_words(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipCancel, PermissionKey::MembersMembershipReactivate, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MembersMembershipPlanChangeDelete, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MoneyRefundOrderCreate, PermissionKey::MoneyPaymentEdit, PermissionKey::MoneyRefundCreate, PermissionKey::MoneyRefundOrderConfirm, PermissionKey::MoneyRefundOrderSettle);
        $path = '/api/v1/memberships/'.self::MEMBERSHIP;
        $this->api->always('GET', $path, 200, self::membership(self::MEMBERSHIP));
        $this->api->answer('POST', $path.'/planChanges', 400, self::refusal('malformed', 'Some fields aren\'t valid. Check them and try again.', ['refundAmount' => 'The refund is now $6.00. Review it again.']));
        $this->api->answer('POST', $path.'/planChanges/preview', 200, self::down(1000, 'paymentMethod', 600));
        $send = ['idempotencyKey' => str_repeat('ab', 16), 'planId' => self::FAMILY, 'effectiveOn' => self::on('+0 days'), 'atTermEnd' => self::on('+21 days'), 'shownTotal' => '0 USD', 'takesEffect' => 'now', 'refundAmount' => '1000', 'refundCurrency' => 'USD'];

        $this->from(self::REVIEW)->post(self::CHANGES, [...$send, 'etag' => '"rTestTag"'])->assertRedirect('http://localhost'.self::REVIEW);

        $this->get(self::REVIEW)->assertOk()->assertSeeInOrder(['The refund is now $6.00. Review it again.', 'Now, with a refund of $6.00 to the payment method that paid and $4.00 left as the payer&#039;s credit'], false)
            ->assertSee('name="refundAmount" value="600"', false);
        $this->assertSame(['planId' => self::FAMILY, 'effectiveOn' => self::on('+0 days'), 'expectedTotal' => ['amount' => 0, 'currency' => 'USD'], 'takesEffect' => 'now', 'refundAmount' => ['amount' => 1000, 'currency' => 'USD']], $this->api->callsTo('POST', $path.'/planChanges')[0]['body']);
    }

    public function test_a_scheduled_change_says_its_day_and_cancel_change_removes_it(): void
    {
        $this->holding(PermissionKey::MembersMembershipView, PermissionKey::MembersFreeMonthGrantView, PermissionKey::MembersMembershipCancel, PermissionKey::MembersMembershipReactivate, PermissionKey::MembersMembershipPlanChangeCreate, PermissionKey::MembersMembershipPlanChangeDelete, PermissionKey::MembersMembershipPlanChangeCreate);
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
