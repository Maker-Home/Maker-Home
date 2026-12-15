<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Money\Payments\PaymentList;
use App\Http\Controllers\Admin\Money\Payments\ShowPayment;
use App\Http\Controllers\Admin\Money\Payments\StuckChargeList;
use App\Http\Controllers\Admin\Money\Payments\StuckRefundList;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Kit\NoPermission;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\InPlace;
use Tests\Support\PageCells;

/**
 * The admin's payments (docs/design.md PAY-5, PAY-10, PAY-11, PAY-16, PAY-24, W-15, W-123), with the
 * client faked: the list under the list's bar, kept to a payer another page sets, and one payment, every
 * amount drawn as money; a refund in its two steps, the
 * order moving nothing and the confirmation asking a reauthentication, with the question of the
 * paid-through day for dues; a disputed payment offering no refund; a payment awaiting a decision with
 * its two ways out; money given back outside; a refund and a charge settled by hand; the payment's
 * charge, dispute and refunds waiting; the stuck charges and refunds; and the calls each page makes.
 */
final class PaymentsScreensTest extends AdminScreenTestCase
{
    /** Everything the treasurer does on these pages. */
    private const array TREASURER = ['money.charge.view', 'money.refundOrder.view', 'money.payment.view', 'money.charge.view', 'money.refundOrder.view', 'money.refundOrder.create', 'money.payment.edit', 'money.refund.create', 'money.refundOrder.confirm', 'money.refundOrder.settle', 'money.creditPayoutOrder.create', 'money.creditPayoutOrder.confirm', 'money.creditPayoutOrder.view', 'money.payment.releaseCredit', 'money.charge.settle', 'money.dispute.view', 'money.invoice.view', 'money.account.view'];

    public function test_the_list_draws_each_payment_as_money_leads_to_its_page_and_stands_in_the_money_group(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/payments', 200, A::list([
            M::payment('first', ['refunded' => M::money(1250)]),
            M::payment('second', ['awaitingDecision' => true, 'leftAsCredit' => M::money(5000), 'paidLines' => [], 'method' => 'cash']),
        ], 'nextPayments'));

        $page = $this->get('/admin/payments');

        self::assertAdminPage($page);
        self::assertMenuOffers($page, 'Payments');
        $page->assertSeeInOrder(['Payment', 'Payer', 'Received', 'Method', 'Amount', 'Refunded', 'Credit']);
        $page->assertSeeInOrder(['P-FIRST', 'Sample Payer', '15 Jan 2030', 'Card or online', '$50.00', '$12.50']);
        $page->assertSeeInOrder(['P-SECON', 'Waiting for a decision', 'Cash', '$50.00']);
        $this->assertSame(['$50.00', '$50.00'], PageCells::of($page, 'paymentAmount'));
        PageCells::assertNoneHolds($page, '5000');
        PageCells::assertNoneHolds($page, 'USD');
        $page->assertSee('href="http://localhost/admin/payments/'.A::id('first').'?from=%2Fadmin%2Fpayments"', false);
        $page->assertSee('href="http://localhost/admin/payments?cursor=nextPayments"', false);
        $page->assertSee('href="http://localhost/admin/charges/stuck" data-testid="stuckChargesLink">Stuck charges</a>', false);
        $page->assertSee('href="http://localhost/admin/refundOrders/stuck" data-testid="stuckRefundsLink">Stuck refunds</a>', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/disputes'), 'The list asks only for the payments.');
    }

    public function test_the_payments_screen_registers_its_three_lists_declarations_each_stepping(): void
    {
        $list = PaymentList::declaration();

        $this->assertEquals($list, app(ListRegistry::class)->named(PaymentList::ROUTE, PaymentList::OPERATION));
        $this->assertEquals(StuckChargeList::declaration(), app(ListRegistry::class)->named(StuckChargeList::ROUTE, StuckChargeList::OPERATION));
        $this->assertEquals(StuckRefundList::declaration(), app(ListRegistry::class)->named(StuckRefundList::ROUTE, StuckRefundList::OPERATION));
        $this->assertSame(PaymentList::class, $list->neighbors);
        $this->assertSame(StuckChargeList::class, StuckChargeList::declaration()->neighbors);
        $this->assertSame(StuckRefundList::class, StuckRefundList::declaration()->neighbors);
        $this->assertSame([], StuckChargeList::declaration()->filters, 'The stuck lists set stuck by their route, so their address holds their page alone.');
        $this->assertSame([], StuckRefundList::declaration()->filters);
        $this->assertSame([], $list->views);
        $this->assertSame([], $list->orders);
        $this->assertSame(['personId'], $list->filterFields());
        $this->assertTrue($list->filters[0]->elsewhere);
    }

    public function test_the_list_kept_to_one_payer_asks_for_theirs_carries_them_and_offers_every_payment(): void
    {
        $this->signInHolding([...self::TREASURER, 'reports.report.view', 'reports.reportRun.create', 'reports.reportRun.view']);
        $this->api->respond('GET', '/api/v1/payments', 200, A::list([M::payment('first')], 'nextPayments'));

        $html = (string) $this->get('/admin/payments?personId='.A::id('payer'))->assertOk()->getContent();

        $this->assertSame(['personId' => A::id('payer'), 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/payments')[0]['query']);
        $this->assertMatchesRegularExpression('#data-testid="payerFilter">\s*Showing the payments of Sample Payer\.\s*<a href="http://localhost/admin/payments" data-mh-target="listElsewhere listBar listResults">Show every payment</a>#', $html);
        $this->assertStringNotContainsString('data-testid="pill-', $html, 'The payer has no pill.');
        $this->assertStringContainsString('href="http://localhost/admin/payments?personId='.A::id('payer').'&amp;cursor=nextPayments"', $html);
        $this->assertStringContainsString('href="http://localhost/admin/listViews/new?from=%2Fadmin%2Fpayments%3FpersonId%3D'.A::id('payer').'"', $html, 'A view saved here keeps the payer.');
    }

    public function test_the_bar_offers_views_and_no_export_and_the_chips_lead_to_the_two_pages(): void
    {
        $this->signInHolding([...self::TREASURER, 'money.recoveryCase.view']);
        $this->api->respond('GET', '/api/v1/payments', 200, A::list([]));

        $html = (string) $this->get('/admin/payments')->assertOk()->getContent();

        $this->assertStringContainsString('<summary class="btn mh-btn--soft">Views<', $html);
        $this->assertStringContainsString('data-testid="noSavedViews">No saved views yet</p>', $html);
        $this->assertStringNotContainsString('<form method="get"', self::between($html, 'data-testid="listBar"', '<ol class="mh-tour"'), 'With nothing to set, the bar draws no form and no Apply.');
        $this->assertStringNotContainsString('data-testid="exportForm"', $html, 'The payments are not exported from their page.');
        $this->assertLessThan(strpos($html, 'data-testid="listBar"'), strpos($html, 'data-testid="paymentsFilter"'), 'All payments and To recover stand above the bar.');
        $this->assertStringContainsString('href="http://localhost/admin/recoveryCases?status=retrying%2CwaitingOnMember%2CwithAdmins&amp;view=built-in-open"', $html, 'To recover opens the board\'s Open view.');
        foreach (['data-testid="savedViews"', 'data-testid="saveView"'] as $gone) {
            $this->assertStringNotContainsString($gone, $html);
        }
        $this->assertSame([['reportKey' => 'paymentList', 'mine' => 'false', 'limit' => '200']], array_column($this->api->callsTo('GET', '/api/v1/savedViews'), 'query'), 'The page reads the payments and the saved views of their report.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/payments'));
    }

    public function test_to_recover_is_drawn_disabled_for_a_person_who_may_not_list_the_cases(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/payments', 200, A::list([]));

        $html = (string) $this->get('/admin/payments')->assertOk()->getContent();

        $this->assertStringContainsString('<a class="opacity-50" aria-disabled="true" title="'.NoPermission::WORDS.'">To recover<', $html);
        $this->assertStringNotContainsString('href="http://localhost/admin/recoveryCases"', $html);
        $this->assertMatchesRegularExpression('#<a href="http://localhost/admin/payments"[^>]*\saria-current="page"\s*>All payments<#', $html);
    }

    public function test_an_address_the_reader_mends_is_answered_with_a_redirect_before_anything_is_read(): void
    {
        $this->signInHolding(self::TREASURER);

        $this->get('/admin/payments?personId=short&savedViewId='.A::id('mine'))->assertStatus(303)->assertRedirect('http://localhost/admin/payments');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/payments'));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/savedViews'));
    }

    public function test_a_role_that_may_not_list_payments_is_shown_no_entry_and_the_apis_refusal(): void
    {
        $this->signInHolding(['members.person.identify', 'members.personList.view']);
        $this->api->respond('GET', '/api/v1/payments', 403, A::refusal('permissionMissing', 'You may not see the payments. Ask for a role that holds the permission.', permission: 'money.payment.view'));

        $page = $this->get('/admin/payments');

        self::assertMenuDisables($page, 'Payments');
        $page->assertSee('You may not see the payments. Ask for a role that holds the permission.')->assertDontSee('A developer\'s message the page never shows.');
    }

    public function test_a_payment_shows_what_it_paid_its_refunds_and_credit_as_money_and_offers_both_refunds(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', [
            'refunds' => [M::refund('refund', 1000)], 'refunded' => M::money(1000), 'note' => 'Check 1042.',
        ]));

        $page = $this->get('/admin/payments/'.A::id('payment'));

        self::assertAdminPage($page);
        $page->assertSee('Payment P-PAYMEN')->assertSee('$50.00 from Sample Payer, received 15 Jan 2030.');
        $page->assertSee('data-testid="glanceRefunded"><a href="#paymentRefunds">$10.00</a>', false)->assertSee('data-testid="glanceRefundable"><a href="#paymentRefunds">$40.00</a>', false)->assertSee('data-testid="glanceCredit"><a href="#paymentSummary">None</a>', false);
        $page->assertSee('<dt>Note</dt><dd data-testid="note">Check 1042.</dd>', false);
        $page->assertSeeInOrder(['What it paid', 'I-INVOIC', 'Sample dues', '$50.00', 'Refunds', '$10.00', 'A sample reason.']);
        $page->assertSee('data-testid="refund">Refund</a>', false)->assertSee('data-testid="recordExternalRefund"', false);
        $page->assertDontSee('data-testid="disputed"', false);
        $this->assertStringContainsString('data-testid="glanceFigure">$50.00</p>', (string) $page->getContent());
        $this->assertSame(['$50.00'], PageCells::of($page, 'paidAmount'));
        $this->assertSame(['$10.00'], PageCells::of($page, 'refundAmount'));
        PageCells::assertNoneHolds($page, '5000');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/payments/'.A::id('payment')));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/disputes'), 'The payment\'s read names its dispute: no list is read.');
        $page->assertDontSee('data-testid="chargeLink"', false)->assertDontSee('data-testid="disputeOfCharge"', false)->assertDontSee('Refunds waiting');
    }

    public function test_a_payment_says_billed_to_the_legal_name_it_keeps_where_the_answer_gives_it_and_nothing_where_it_does_not(): void
    {
        $this->signInHolding([...self::TREASURER, 'members.person.view']);
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', ['payerLegalName' => 'Sample Legal Payer']));
        $this->api->respond('GET', '/api/v1/payments/'.A::id('other'), 200, M::payment('other'));

        $named = $this->get('/admin/payments/'.A::id('payment'));
        $unnamed = $this->get('/admin/payments/'.A::id('other'));

        $named->assertOk()->assertSeeInOrder(['data-testid="payer">Sample Payer</a></p>', '<dt>Dispute</dt>', '<dt>Billed to</dt><dd data-testid="billedTo">Sample Legal Payer</dd>'], false);
        $unnamed->assertOk()->assertSee('data-testid="payer">Sample Payer</a></p>', false)->assertDontSee('Billed to')->assertDontSee('data-testid="billedTo"', false);
    }

    public function test_a_payment_with_an_open_dispute_offers_no_refund_and_says_why(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', ['chargeId' => A::id('charge'), 'dispute' => ['id' => A::id('dispute'), 'etag' => '"r9e40d60514dc440c7a533579f2bf105c"', 'state' => 'opened']]));

        $page = $this->get('/admin/payments/'.A::id('payment'));

        $page->assertSee('This payment was disputed with the payer\'s bank, so it is not refunded here.', false);
        $page->assertSee('href="http://localhost/admin/disputes/'.A::id('dispute').'"', false);
        $page->assertDontSee('data-testid="refund"', false);
        $page->assertSee('data-testid="recordExternalRefund"', false);
    }

    public function test_a_payment_a_lost_dispute_refunded_offers_no_refund_even_where_disputes_cannot_be_listed(): void
    {
        $this->signInHolding(['money.payment.view', 'money.charge.view', 'money.refundOrder.view', 'money.refundOrder.create', 'money.payment.edit', 'money.refund.create', 'money.refundOrder.confirm', 'money.refundOrder.settle']);
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', ['refunds' => [M::refund('lost', 2000, 'dispute')], 'refunded' => M::money(2000)]));

        $page = $this->get('/admin/payments/'.A::id('payment'));

        $page->assertSee('data-testid="disputed"', false)->assertDontSee('data-testid="refund"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/disputes'), 'A caller who may not see disputes is not made to ask for them.');
    }

    public function test_a_payment_awaiting_a_decision_offers_its_two_ways_out_naming_the_amount_and_the_person(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', ['awaitingDecision' => true, 'leftAsCredit' => M::money(2000), 'paidLines' => []]));

        $page = $this->get('/admin/payments/'.A::id('payment'));

        $page->assertSee('Waiting for your decision')->assertSee('$20.00 of this payment could not be applied to anything.');
        $page->assertSee('data-testid="refund">Refund</a>', false);
        $page->assertSee('Keep $20.00 as credit for Sample Payer?')->assertSee('data-testid="releaseForm"', false);
        $page->assertSee('It paid no line of any invoice.');
    }

    public function test_keeping_the_credit_sends_the_reason_with_its_key_through_a_reauthentication(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/payments/'.A::id('payment').'/releaseCredit';
        $from = '/admin/payments/'.A::id('payment');

        $again = $this->sendThroughReauthentication('POST', $path, 200, M::payment('payment'), $from, 'POST', $from.'/creditRelease',
            ['etag' => '"rTestTag"', 'reason' => 'Keep it for the next term.', 'idempotencyKey' => str_repeat('a', 32)], 'releasePaymentCredit', ['paymentId' => A::id('payment')]);

        $again->assertRedirect('http://localhost'.$from);
        $this->assertSame(['reason' => 'Keep it for the next term.'], $this->api->callsTo('POST', $path)[1]['body']);
        $this->assertSame(str_repeat('a', 32), $this->api->callsTo('POST', $path)[1]['headers']['Idempotency-Key']);
        $this->assertSame('Credit released', session('admin.done'));
    }

    public function test_a_role_that_may_not_refund_is_drawn_both_refunds_disabled(): void
    {
        $this->signInHolding(['money.payment.view', 'money.charge.view', 'money.refundOrder.view']);
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));

        $page = $this->get('/admin/payments/'.A::id('payment'));

        self::assertControlDisabled($page, 'refund');
        self::assertControlDisabled($page, 'recordExternalRefund');
        $page->assertDontSee('href="http://localhost/admin/payments/'.A::id('payment').'/refund"', false);
        $this->assertControlsDisabledNotLeftOut('/admin/payments/'.A::id('payment'), [PermissionKey::MoneyPaymentView, PermissionKey::MoneyChargeView, PermissionKey::MoneyRefundOrderView], function (): void {
            $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));
            // A person who may read the postings to the books is asked for the payment's, which has none, and for the books' name.
            $this->api->respond('GET', '/api/v1/accountingPostings', 200, A::list([]));
            $this->api->respond('GET', '/api/v1/plugins', 200, A::list([]));
        });
    }

    public function test_the_refund_form_asks_whether_the_day_moves_back_only_for_dues_with_no_chosen(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', ['refunded' => M::money(1000)]));

        $form = $this->get('/admin/payments/'.A::id('payment').'/refund');

        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Refund payment P-PAYMEN', 'Nothing is refunded yet', 'Amount to refund, in USD', 'Reason', 'Amount to refund from each line', 'Does the member\'s paid-through day move back?', 'Order the refund']);
        $form->assertSee('value="40.00"', false)->assertSee('At most $40.00');
        $form->assertSee('name="movesPaidThroughBack" value="no" checked', false)->assertDontSee('value="yes" checked', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/payments/'.A::id('payment')));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/invoices/'.A::id('invoice')), 'The paid line\'s type names the dues: no invoice is read.');
    }

    public function test_the_refund_form_of_a_fee_asks_no_question_of_the_day(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', ['paidLines' => [[...M::paidLine('invoice', 'line', 5000), 'type' => 'fee']]]));

        $this->get('/admin/payments/'.A::id('payment').'/refund')->assertOk()->assertDontSee('paid-through day');
    }

    public function test_ordering_a_refund_sends_it_in_minor_units_moves_nothing_and_goes_on_to_the_confirmation(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('POST', '/api/v1/payments/'.A::id('payment').'/refundOrders', 201, M::refundOrder('order', ['movesPaidThroughBack' => true]));

        $this->post('/admin/payments/'.A::id('payment').'/refundOrders', [
            'amount' => '50', 'reason' => 'Moved away.', 'currency' => 'USD', 'movesPaidThroughBack' => 'yes',
            'lines' => [A::id('line') => '50.00', A::id('other') => ''], 'idempotencyKey' => str_repeat('b', 32),
        ])->assertRedirect('http://localhost/admin/refundOrders/'.A::id('order').'?from='.rawurlencode('/admin/payments/'.A::id('payment')));

        $sent = $this->api->callsTo('POST', '/api/v1/payments/'.A::id('payment').'/refundOrders')[0];
        $this->assertSame(['amount' => ['amount' => 5000, 'currency' => 'USD'], 'reason' => 'Moved away.', 'lines' => [['lineId' => A::id('line'), 'amount' => 5000]], 'movesPaidThroughBack' => true], $sent['body']);
        $this->assertSame(str_repeat('b', 32), $sent['headers']['Idempotency-Key']);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/refundOrders/'.A::id('order').'/confirm'), 'Ordering confirms nothing.');
        $this->assertSame('Refund ordered', session('admin.done'));
    }

    public function test_a_refund_with_no_lines_typed_and_no_yes_leaves_both_out(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('POST', '/api/v1/payments/'.A::id('payment').'/refundOrders', 201, M::refundOrder('order'));

        $this->post('/admin/payments/'.A::id('payment').'/refundOrders', ['amount' => '12.5', 'reason' => 'Part.', 'currency' => 'USD', 'movesPaidThroughBack' => 'no', 'idempotencyKey' => str_repeat('c', 32)]);

        $this->assertSame(['amount' => ['amount' => 1250, 'currency' => 'USD'], 'reason' => 'Part.'], $this->api->callsTo('POST', '/api/v1/payments/'.A::id('payment').'/refundOrders')[0]['body']);
    }

    public function test_an_amount_that_cannot_be_read_is_marked_and_a_refused_refund_is_shown_in_the_apis_words(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));
        $form = '/admin/payments/'.A::id('payment').'/refund';

        $this->assertBackWithRefusal($this->post('/admin/payments/'.A::id('payment').'/refundOrders', ['amount' => 'fifty', 'reason' => 'x', 'currency' => 'USD']), $form,
            'Nothing was sent. Correct the fields marked.', 'refund-amount');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/payments/'.A::id('payment').'/refundOrders'));

        $this->api->respond('POST', '/api/v1/payments/'.A::id('payment').'/refundOrders', 422, A::refusal('paidThroughStays', 'The paid-through day moves back only for the whole of a term\'s dues.'));
        $this->assertBackWithRefusal($this->post('/admin/payments/'.A::id('payment').'/refundOrders', ['amount' => '10', 'reason' => 'x', 'currency' => 'USD', 'movesPaidThroughBack' => 'yes']), $form,
            'The paid-through day moves back only for the whole of a term\'s dues.');
    }

    public function test_the_confirmation_names_the_amount_and_the_person_before_the_press_and_viewing_it_moves_nothing(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/refundOrders/'.A::id('order'), 200, M::refundOrder('order', ['movesPaidThroughBack' => true]));
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));

        $page = $this->get('/admin/refundOrders/'.A::id('order'));

        self::assertAdminPage($page);
        $page->assertSee('Refund of $50.00 to Sample Payer')->assertSee('Waiting for your confirmation');
        $page->assertSee('Confirm it in More to refund $50.00 to Sample Payer');
        $page->assertSee('Refund $50.00 to Sample Payer?')->assertSee('Refund $50.00');
        $page->assertSeeInOrder(['Lines refunded', 'Sample dues (I-INVOIC)', '$50.00']);
        $page->assertSee('Moves back once the money has gone back');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/refundOrders/'.A::id('order').'/confirm'));
    }

    public function test_a_confirmation_is_sent_only_once_the_reauthentication_is_given(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/refundOrders/'.A::id('order').'/confirm';
        $from = '/admin/refundOrders/'.A::id('order');

        $again = $this->sendThroughReauthentication('POST', $path, 202, M::refundOrder('order', ['state' => 'ordered']), $from, 'POST', $from.'/confirmation',
            ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('d', 32)], 'confirmRefundOrder', ['refundOrderId' => A::id('order')]);

        $again->assertRedirect('http://localhost'.$from);
        $this->assertSame('Refund confirmed', session('admin.done'));
    }

    public function test_a_confirmation_refused_without_its_reauthentication_moves_nothing_and_draws_the_dialog(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/refundOrders/'.A::id('order').'/confirm';
        $this->api->respond('POST', $path, 403, A::refusal('reauthenticationNeeded', 'Confirm it is you first.'));
        $this->api->respond('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());

        $this->from('/admin/refundOrders/'.A::id('order'))->post('/admin/refundOrders/'.A::id('order').'/confirmation', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('e', 32)])
            ->assertRedirect('/admin/refundOrders/'.A::id('order'));

        $this->assertCount(1, $this->api->callsTo('POST', $path), 'Only the refused call was made.');
        $this->assertNull(session('admin.done'), 'Nothing says it went through.');
        $this->assertIsArray(session('reauthentications.dialog'));
    }

    public function test_a_confirmation_of_a_disputed_payment_is_refused_in_the_apis_words(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('POST', '/api/v1/refundOrders/'.A::id('order').'/confirm', 409, A::refusal('paymentDisputed', 'This payment is disputed with the payer\'s bank, so it is not refunded here.'));
        $this->api->respond('GET', '/api/v1/refundOrders/'.A::id('order'), 200, M::refundOrder('order'));
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));

        $this->from('/admin/refundOrders/'.A::id('order'))->post('/admin/refundOrders/'.A::id('order').'/confirmation', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('f', 32)]);

        $page = (string) $this->get('/admin/refundOrders/'.A::id('order'))->getContent();
        $head = InPlace::part($page, 'refundHead');
        $this->assertStringContainsString('This payment is disputed with the payer\'s bank, so it is not refunded here.', $head, 'The refusal stands in Confirm\'s box, in the head the press redraws.');
        $this->assertStringContainsString('data-mh-confirm-action-opens', $head, 'The box opens again, so the refusal is in front of the person.');
    }

    public function test_a_refund_under_way_offers_no_confirmation_and_a_stuck_or_contradicted_one_is_settled_by_hand(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/refundOrders/'.A::id('order'), 200, M::refundOrder('order', ['state' => 'sending', 'confirmedAt' => A::MOMENT, 'stuck' => true]));
        $this->api->respond('GET', '/api/v1/refundOrders/'.A::id('order'), 200, M::refundOrder('order', ['state' => 'succeeded', 'reportedOutcome' => 'failed', 'givenBackOn' => M::DAY]));
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));

        $stuck = $this->get('/admin/refundOrders/'.A::id('order'));
        $contradicted = $this->get('/admin/refundOrders/'.A::id('order'));

        $stuck->assertSee('Sent, with no answer yet')->assertSee('data-testid="settleRefund"', false)->assertDontSee('data-testid="confirmRefund"', false);
        $stuck->assertSee('It has waited longer than it should. Look at the payment company\'s own records, then settle it manually.', false);
        $contradicted->assertSee('A later report from the payment company says this refund failed, which is not how it was settled here.')->assertSee('data-testid="settleRefund"', false);
    }

    public function test_settling_a_refund_by_hand_states_what_the_company_shows_through_a_reauthentication(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/refundOrders/'.A::id('order'), 200, M::refundOrder('order', ['state' => 'pending']));
        $form = $this->get('/admin/refundOrders/'.A::id('order').'/settle');
        $form->assertSee('Settle the refund of $50.00 to Sample Payer')->assertSeeInOrder(['The money was refunded', 'Nothing was refunded', 'The payment company\'s id for the refund', 'Refund date']);

        $path = '/api/v1/refundOrders/'.A::id('order').'/settle';
        $from = '/admin/refundOrders/'.A::id('order').'/settle';
        $this->sendThroughReauthentication('POST', $path, 200, M::refundOrder('order', ['state' => 'succeeded']), $from, 'POST', '/admin/refundOrders/'.A::id('order').'/handSettlement',
            ['etag' => '"rTestTag"', 'outcome' => 'givenBack', 'providerReference' => 're_123', 'givenBackOn' => '2030-01-14', 'idempotencyKey' => str_repeat('g', 32)], 'settleRefundByHand', ['refundOrderId' => A::id('order')]);

        $this->assertSame(['outcome' => 'givenBack', 'providerReference' => 're_123', 'givenBackOn' => '2030-01-14'], $this->api->callsTo('POST', $path)[1]['body']);
    }

    public function test_a_refund_not_given_back_sends_neither_its_reference_nor_its_day_and_no_choice_sends_nothing(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/refundOrders/'.A::id('order').'/settle';
        $this->api->respond('POST', $path, 200, M::refundOrder('order', ['state' => 'failed', 'failureReason' => 'providerFault']));
        $this->api->fallback('GET', '/api/v1/refundOrders/'.A::id('order'), 200, M::refundOrder('order', ['state' => 'pending']));

        $this->post('/admin/refundOrders/'.A::id('order').'/handSettlement', ['etag' => '"rTestTag"', 'outcome' => 'notGivenBack', 'providerReference' => 'typed anyway', 'givenBackOn' => '2030-01-14'])
            ->assertRedirect('http://localhost/admin/refundOrders/'.A::id('order'));
        $this->assertSame(['outcome' => 'notGivenBack'], $this->api->callsTo('POST', $path)[0]['body']);

        $this->assertBackWithRefusal($this->post('/admin/refundOrders/'.A::id('order').'/handSettlement', ['etag' => '"rTestTag"']), '/admin/refundOrders/'.A::id('order').'/settle', 'Nothing was sent. Correct the fields marked.');
        $this->assertCount(1, $this->api->callsTo('POST', $path));
    }

    public function test_money_given_back_outside_is_recorded_with_its_day_and_the_dispute_it_answers(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', ['dispute' => ['id' => A::id('dispute'), 'etag' => '"r9e40d60514dc440c7a533579f2bf105c"', 'state' => 'lost']]));
        $form = $this->get('/admin/payments/'.A::id('payment').'/externalRefund');
        $form->assertSeeInOrder(['Record a refund made outside', 'Amount refunded, in USD', 'At most $50.00', 'Refund date', 'Reason', 'The dispute it answers', 'None', 'The dispute of this payment']);

        $path = '/api/v1/payments/'.A::id('payment').'/refunds';
        $this->sendThroughReauthentication('POST', $path, 201, M::refund('refund', 5000, 'dispute'), '/admin/payments/'.A::id('payment').'/externalRefund', 'POST', '/admin/payments/'.A::id('payment').'/externalRefunds',
            ['amount' => '50.00', 'givenBackOn' => '2030-01-14', 'reason' => 'The bank took it back.', 'disputeId' => A::id('dispute'), 'currency' => 'USD', 'idempotencyKey' => str_repeat('h', 32)], 'recordExternalRefund', ['paymentId' => A::id('payment')]);

        $this->assertSame(['amount' => ['amount' => 5000, 'currency' => 'USD'], 'givenBackOn' => '2030-01-14', 'reason' => 'The bank took it back.', 'disputeId' => A::id('dispute')], $this->api->callsTo('POST', $path)[1]['body']);
        $this->assertSame('Refund recorded', session('admin.done'));
    }

    public function test_a_charge_shows_where_it_stands_and_one_stuck_is_settled_by_hand_as_taken(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/charges/'.A::id('charge'), 200, M::charge('charge', ['state' => 'pending', 'stuck' => true, 'settledAt' => null, 'paymentId' => null]));

        $page = $this->get('/admin/charges/'.A::id('charge'));

        self::assertAdminPage($page);
        $page->assertSee('Charge of $18.00 to Sample Payer&#039;s card', false)->assertSee('Waiting for the payment company')->assertSee('Nothing needs charging again.');
        $page->assertSee('data-testid="settleCharge"', false)->assertSee('It has waited longer than it should.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/charges/'.A::id('charge')), 'The page reads the charge once.');
    }

    public function test_settling_a_charge_by_hand_sends_what_the_company_shows_through_a_reauthentication(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/charges/'.A::id('charge').'/settle';
        $from = '/admin/charges/'.A::id('charge').'/settle';

        $this->sendThroughReauthentication('POST', $path, 200, M::charge('charge'), $from, 'POST', '/admin/charges/'.A::id('charge').'/handSettlement',
            ['etag' => '"rTestTag"', 'outcome' => 'taken', 'providerReference' => 'ch_123', 'takenOn' => '2030-01-14', 'idempotencyKey' => str_repeat('i', 32)], 'settleChargeByHand', ['chargeId' => A::id('charge')]);

        $this->assertSame(['outcome' => 'taken', 'providerReference' => 'ch_123', 'takenOn' => '2030-01-14'], $this->api->callsTo('POST', $path)[1]['body']);
        $this->assertSame('Charge settled', session('admin.done'));
    }

    public function test_a_charge_not_taken_sends_its_outcome_alone_and_one_not_stuck_is_refused_in_the_apis_words(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/charges/'.A::id('charge').'/settle';
        $this->api->respond('POST', $path, 200, M::charge('charge', ['state' => 'failed', 'failureReason' => 'neverWorks', 'paymentId' => null]));
        $this->api->respond('POST', $path, 409, A::refusal('chargeNotStuck', 'This charge has not waited long enough to settle manually.'));
        $this->api->fallback('GET', '/api/v1/charges/'.A::id('charge'), 200, M::charge('charge', ['state' => 'sending', 'settledAt' => null, 'paymentId' => null]));

        $this->post('/admin/charges/'.A::id('charge').'/handSettlement', ['etag' => '"rTestTag"', 'outcome' => 'notTaken', 'takenOn' => '2030-01-14']);
        $this->assertSame(['outcome' => 'notTaken'], $this->api->callsTo('POST', $path)[0]['body']);

        $this->assertBackWithRefusal($this->post('/admin/charges/'.A::id('charge').'/handSettlement', ['etag' => '"rTestTag"', 'outcome' => 'taken', 'providerReference' => 'ch_1', 'takenOn' => '2030-01-14']),
            '/admin/charges/'.A::id('charge').'/settle', 'This charge has not waited long enough to settle manually.');
    }

    public function test_a_failed_or_contradicted_charge_says_so_and_a_role_that_may_not_settle_is_drawn_it_disabled(): void
    {
        $this->signInHolding(['money.payment.view', 'money.charge.view', 'money.refundOrder.view']);
        $this->api->respond('GET', '/api/v1/charges/'.A::id('charge'), 200, M::charge('charge', ['state' => 'failed', 'failureReason' => 'payerMustAct', 'paymentId' => null, 'reportedOutcome' => 'succeeded']));

        $page = $this->get('/admin/charges/'.A::id('charge'));

        $page->assertSee('Nothing was charged. The payer must act first: confirm the payment with their bank, or update an expired card.');
        $page->assertSee('A later report from the payment company says this charge went through, which is not how it was settled here.');
        self::assertControlDisabled($page, 'settleCharge');
        $this->assertControlsDisabledNotLeftOut('/admin/charges/'.A::id('charge'), [PermissionKey::MoneyPaymentView, PermissionKey::MoneyChargeView, PermissionKey::MoneyRefundOrderView], function (): void {
            $this->api->respond('GET', '/api/v1/charges/'.A::id('charge'), 200, M::charge('charge', ['state' => 'failed', 'failureReason' => 'payerMustAct', 'paymentId' => null, 'reportedOutcome' => 'succeeded']));
        });
    }

    public function test_a_charge_or_refund_waiting_but_not_stuck_is_not_offered_to_be_settled_by_hand(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/charges/'.A::id('charge'), 200, M::charge('charge', ['state' => 'pending', 'settledAt' => null, 'paymentId' => null]));
        $this->api->respond('GET', '/api/v1/refundOrders/'.A::id('order'), 200, M::refundOrder('order', ['state' => 'pending', 'confirmedAt' => A::MOMENT]));
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));

        $charge = $this->get('/admin/charges/'.A::id('charge'));
        $refund = $this->get('/admin/refundOrders/'.A::id('order'));

        $charge->assertSee('Nothing needs charging again.')->assertDontSee('data-testid="settleCharge"', false)->assertDontSee('data-testid="stuck"', false);
        $refund->assertSee('The payment company is giving the money back.')->assertDontSee('data-testid="settleRefund"', false)->assertDontSee('data-testid="stuck"', false);
    }

    public function test_a_payment_leads_to_its_charge_names_its_dispute_and_lists_the_refunds_waiting(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', [
            'chargeId' => A::id('charge'),
            'dispute' => ['id' => A::id('dispute'), 'etag' => '"r9e40d60514dc440c7a533579f2bf105c"', 'state' => 'won'],
            'openRefundOrders' => [
                ['id' => A::id('waiting'), 'etag' => '"ra807bf3b9e09b716b23fc2f7b5c6c84d"', 'state' => 'awaitingConfirmation', 'amount' => M::money(1500), 'orderedAt' => A::MOMENT],
                ['id' => A::id('sent'), 'etag' => '"rf57d1f15f664c4aad95f99be23e54080"', 'state' => 'pending', 'amount' => M::money(500), 'orderedAt' => A::MOMENT],
            ],
        ]));

        $page = $this->get('/admin/payments/'.A::id('payment'));

        self::assertAdminPage($page);
        $page->assertSee('href="http://localhost/admin/charges/'.A::id('charge').'" data-testid="chargeLink">The charge</a>', false);
        $page->assertSee('href="http://localhost/admin/disputes/'.A::id('dispute').'" data-testid="disputeOfCharge">Won</a>', false);
        $page->assertSee('data-testid="refund">Refund</a>', false)->assertDontSee('data-testid="disputed"', false);
        $page->assertSeeInOrder(['What it paid', 'Refunds waiting', 'Ordered', 'Amount', 'Status', '$15.00', 'Waiting for your confirmation', '$5.00', 'Waiting for the payment company', 'Refunds']);
        $page->assertSee('href="http://localhost/admin/refundOrders/'.A::id('waiting').'"', false)->assertSee('href="http://localhost/admin/refundOrders/'.A::id('sent').'"', false);
        $this->assertSame(['$15.00', '$5.00'], PageCells::of($page, 'refundWaitingAmount'));
        PageCells::assertNoneHolds($page, 'awaitingConfirmation');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/payments/'.A::id('payment')));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/disputes'));
    }

    public function test_the_stuck_charges_are_listed_newest_first_each_leading_to_its_page(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/charges', 200, A::list([
            M::charge('first', ['state' => 'pending', 'stuck' => true, 'settledAt' => null, 'paymentId' => null]),
            M::charge('second', ['state' => 'sending', 'stuck' => true, 'settledAt' => null, 'paymentId' => null, 'payer' => null, 'amount' => M::money(2500)]),
        ], 'nextCharges'));
        $this->api->respond('GET', '/api/v1/charges', 200, A::list([]));

        $page = $this->get('/admin/charges/stuck');

        self::assertAdminPage($page);
        $page->assertSee('Stuck charges')->assertSeeInOrder(['Ordered', 'Payer', 'Amount', 'Status']);
        $page->assertSeeInOrder(['Sample Payer', '$18.00', 'Waiting for the payment company', 'No one on record yet', '$25.00', 'Sent, with no answer yet']);
        $this->assertSame(['$18.00', '$25.00'], PageCells::of($page, 'chargeAmount'));
        PageCells::assertNoneHolds($page, '1800');
        $page->assertSee('href="http://localhost/admin/charges/'.A::id('first').'?from=%2Fadmin%2Fcharges%2Fstuck" data-testid="chargeLink"', false);
        $page->assertSee('href="http://localhost/admin/charges/stuck?cursor=nextCharges"', false);
        $this->assertSame(['stuck' => 'true', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/charges')[0]['query']);

        $this->get('/admin/charges/stuck?cursor=nextCharges')->assertSee('No charge is stuck.');
        $this->assertSame(['stuck' => 'true', 'cursor' => 'nextCharges', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/charges')[1]['query']);
    }

    public function test_the_stuck_refunds_are_listed_newest_first_each_leading_to_its_page(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/refundOrders', 200, A::list([
            M::refundOrder('order', ['state' => 'pending', 'stuck' => true, 'confirmedAt' => A::MOMENT]),
        ], 'nextOrders'));
        $this->api->respond('GET', '/api/v1/refundOrders', 200, A::list([]));

        $page = $this->get('/admin/refundOrders/stuck');

        self::assertAdminPage($page);
        $page->assertSee('Stuck refunds')->assertSeeInOrder(['Ordered', 'Payer', 'Amount', 'Status', 'Sample Payer', '$50.00', 'Waiting for the payment company']);
        $this->assertSame(['$50.00'], PageCells::of($page, 'refundOrderAmount'));
        $page->assertSee('href="http://localhost/admin/refundOrders/'.A::id('order').'?from=%2Fadmin%2FrefundOrders%2Fstuck" data-testid="refundOrderLink"', false);
        $page->assertSee('href="http://localhost/admin/refundOrders/stuck?cursor=nextOrders"', false);
        $this->assertSame(['stuck' => 'true', 'returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/refundOrders')[0]['query']);

        $this->get('/admin/refundOrders/stuck')->assertSee('No refund is stuck.');
    }

    public function test_a_role_that_may_not_list_payments_is_shown_the_apis_refusal_on_both_stuck_lists(): void
    {
        $this->signInHolding(['money.payment.view', 'money.charge.view', 'money.refundOrder.view']);
        $refusal = A::refusal('permissionMissing', 'You may not see every payer\'s money. Ask for a role that holds the permission.', permission: 'money.payment.view');
        $this->api->respond('GET', '/api/v1/charges', 403, $refusal);
        $this->api->respond('GET', '/api/v1/refundOrders', 403, $refusal);

        $this->get('/admin/charges/stuck')->assertSee('You may not see every payer&#039;s money.', false)->assertDontSee('No charge is stuck.');
        $this->get('/admin/refundOrders/stuck')->assertSee('You may not see every payer&#039;s money.', false)->assertDontSee('No refund is stuck.');
    }

    public function test_the_task_list_of_payments_with_no_member_leads_each_payment_to_its_page(): void
    {
        $this->signInHolding([...self::TREASURER, 'members.person.view', 'members.personPhoto.view']);
        $this->api->respond('GET', '/api/v1/taskLists/paymentsWithNoMember/tasks', 200, A::list([[
            'id' => A::id('item'),
            'etag' => '"r02a14b729eda00de5eca29689255fa5b"', 'taskListKey' => 'paymentsWithNoMember', 'record' => ['type' => 'payment', 'id' => A::id('payment'), 'etag' => '"ra1482a6269c30d8d78393c88af8ae7a9"'],
            'person' => A::personSummary('payer', 'Sample Payer'), 'since' => A::MOMENT, 'assignee' => null, 'assignedAt' => null, 'title' => null, 'count' => null, 'lastSeenAt' => null, 'lastResolution' => null, 'fingerprint' => null, 'reimbursementRequest' => null, 'accountingPosting' => null, 'violationReview' => null, 'notes' => [],
            'securityEvent' => null, 'pluginId' => null, 'staleBackup' => null, 'teachingOffer' => null, 'instructorApplication' => null, 'refundNotMade' => null, 'personEarning' => null, 'sessionListing' => null, 'firstTerm' => null, 'sourceRoll' => null, 'unitToClear' => null,
        ]]));

        $page = $this->get('/admin/taskLists/paymentsWithNoMember');

        $page->assertSee('href="http://localhost/admin/payments/'.A::id('payment').'" data-testid="itemLeadsTo">The payment</a>', false);
    }

    public function test_a_payment_that_could_not_be_applied_says_what_it_paid_for_and_why_it_was_not_given(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', [
            'awaitingDecision' => true, 'leftAsCredit' => M::money(4000), 'paidLines' => [],
            'purchase' => ['id' => A::id('purchase'), 'etag' => '"rb63ac3588b01ceb6ab5c45dbe90c148b"', 'type' => 'registration', 'subject' => ['type' => 'event', 'id' => A::id('event'), 'etag' => '"r3121bf603d1ef46dc12687da59bc963c"', 'name' => 'Intro to welding'],
                'state' => 'unfulfilled', 'unfulfilledReason' => 'The last seat was taken while the card was charged.'],
        ]));

        $page = $this->get('/admin/payments/'.A::id('payment'));

        self::assertAdminPage($page);
        $page->assertSeeInOrder(['Waiting for your decision', 'It paid for a place at a session: Intro to welding.', 'It was not given: The last seat was taken while the card was charged.']);
        $page->assertSeeInOrder(['data-testid="refund">Refund</a>', 'Keep it as credit'], false);
        $page->assertSeeInOrder(['Paid for', 'A place at a session: Intro to welding', 'Paid, and not given']);
        $page->assertDontSee('unfulfilled')->assertDontSee('registration');
    }

    public function test_a_stuck_charge_with_no_person_on_it_says_so_and_what_it_was_for_and_is_settled_by_hand(): void
    {
        $this->signInHolding(self::TREASURER);
        $charge = M::charge('charge', ['payer' => null, 'purchaseId' => A::id('purchase'), 'state' => 'sending', 'settledAt' => null, 'paymentId' => null, 'lines' => [], 'description' => 'Intro to welding', 'stuck' => true]);
        $this->api->respond('GET', '/api/v1/charges/'.A::id('charge'), 200, $charge);
        $this->api->respond('GET', '/api/v1/charges/'.A::id('charge'), 200, $charge);

        $page = $this->get('/admin/charges/'.A::id('charge'));
        $form = $this->get('/admin/charges/'.A::id('charge').'/settle');

        self::assertAdminPage($page);
        $page->assertSee('Charge of $18.00 to a buyer not yet on record')->assertSee('No person is on this charge yet. It is for Intro to welding');
        $page->assertSee('No one on record yet')->assertSee('data-testid="settleCharge"', false);
        $form->assertSee('Settle the charge of $18.00 for Intro to welding')->assertSeeInOrder(['It was charged', 'Nothing was charged']);

        $path = '/api/v1/charges/'.A::id('charge').'/settle';
        $this->sendThroughReauthentication('POST', $path, 200, ['etag' => '"rf43ed3e26d435a4361c9ddf98402b606"', ...$charge, 'state' => 'succeeded', 'payer' => A::personSummary('buyer', 'New Buyer'), 'paymentId' => A::id('payment'), 'settledAt' => A::MOMENT],
            '/admin/charges/'.A::id('charge').'/settle', 'POST', '/admin/charges/'.A::id('charge').'/handSettlement',
            ['etag' => '"rTestTag"', 'outcome' => 'taken', 'providerReference' => 'ch_777', 'takenOn' => '2030-01-14', 'idempotencyKey' => str_repeat('k', 32)], 'settleChargeByHand', ['chargeId' => A::id('charge')]);
        $this->assertSame(['outcome' => 'taken', 'providerReference' => 'ch_777', 'takenOn' => '2030-01-14'], $this->api->callsTo('POST', $path)[1]['body']);
        $this->assertSame('Charge settled', session('admin.done'));

        $this->api->respond('POST', $path, 200, ['etag' => '"rf43ed3e26d435a4361c9ddf98402b606"', ...$charge, 'state' => 'failed', 'failureReason' => 'providerFault', 'settledAt' => A::MOMENT]);
        $this->post('/admin/charges/'.A::id('charge').'/handSettlement', ['etag' => '"rTestTag"', 'outcome' => 'notTaken', 'idempotencyKey' => str_repeat('j', 32)])
            ->assertRedirect('http://localhost/admin/charges/'.A::id('charge'));
        $this->assertSame(['outcome' => 'notTaken'], $this->api->callsTo('POST', $path)[2]['body']);
        $this->assertSame('Charge settled', session('admin.done'));
    }

    public function test_a_payment_the_import_brought_with_no_charge_id_asks_for_one_and_offers_no_refund_from_here(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', ['broughtByImport' => true, 'providerReference' => null]));

        $page = $this->get('/admin/payments/'.A::id('payment'));

        $page->assertOk()->assertSee('This payment was charged before this system. To refund it from here, copy the charge\'s ID from the payment company\'s dashboard.', false)
            ->assertDontSee('data-testid="done"', false)->assertSee('href="http://localhost/admin/payments/'.A::id('payment').'/providerReference" data-mh-modal data-mh-target="'.ShowPayment::ACTS.'" data-testid="providerReferenceCheck">Check a charge</a>', false)
            ->assertDontSee('data-testid="refund"', false)->assertSee('data-testid="recordExternalRefund"', false);
    }

    public function test_a_payment_whose_charge_matched_says_so_offers_its_refund_and_a_change(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', ['broughtByImport' => true, 'providerReference' => 'ch_sampleCharge01']));

        $page = $this->get('/admin/payments/'.A::id('payment'));

        $page->assertOk()->assertSee('Charge ID ch_sampleCharge01. It matches this payment.')->assertSee('data-testid="refund">Refund</a>', false)
            ->assertSee('data-testid="providerReferenceCheck">Check another charge</a>', false)->assertDontSee('This payment was charged before this system.');
    }

    public function test_checking_a_charge_sends_its_id_through_a_reauthentication(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/payments/'.A::id('payment').'/providerReference';
        $from = '/admin/payments/'.A::id('payment');

        $again = $this->sendThroughReauthentication('PUT', $path, 200, M::payment('payment', ['broughtByImport' => true, 'providerReference' => 'ch_sampleCharge01']), $from, 'POST', $from.'/providerReference',
            ['etag' => '"rTestTag"', 'providerReference' => ' ch_sampleCharge01 '], 'setPaymentProviderReference', ['paymentId' => A::id('payment')]);

        $again->assertRedirect('http://localhost'.$from);
        $this->assertSame(['providerReference' => 'ch_sampleCharge01'], $this->api->callsTo('PUT', $path)[1]['body']);
        $this->assertSame('Reference saved', session('admin.done'));
    }

    /**
     * @return array<string, array{0: string, 1: string}>
     */
    public static function refusedCharges(): array
    {
        return [
            'a charge that does not match' => ['chargeNotMatched', 'That charge is for $45.00, and this payment is $50.00.'],
            'a payment that cannot be refunded here' => ['notRefundableHere', 'The payment company this payment was charged through is not set up here to refund payments.'],
        ];
    }

    #[DataProvider('refusedCharges')]
    public function test_a_charge_refused_shows_the_server_s_sentence_and_the_way_to_refund_it_at_the_company(string $code, string $words): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('PUT', '/api/v1/payments/'.A::id('payment').'/providerReference', 422, A::refusal($code, $words, ['providerReference' => $words]));
        $this->post('/admin/payments/'.A::id('payment').'/providerReference', ['etag' => '"rTestTag"', 'providerReference' => 'ch_another'])->assertRedirect('http://localhost/admin/payments/'.A::id('payment').'/providerReference');
        $this->api->respond('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', ['broughtByImport' => true, 'providerReference' => null]));

        $page = $this->get('/admin/payments/'.A::id('payment').'/providerReference');

        $page->assertOk()->assertSee($words)->assertSee('You can also refund it on the payment company\'s dashboard and', false)
            ->assertSee('href="http://localhost/admin/payments/'.A::id('payment').'/externalRefund"', false);
    }

    /**
     * The part of a page from one text to the next text after it.
     *
     * @param  string  $html  The page.
     * @param  string  $from  Where the part begins.
     * @param  string  $to  Where it ends.
     */
    private static function between(string $html, string $from, string $to): string
    {
        $start = strpos($html, $from);
        self::assertNotFalse($start, 'The page draws '.$from.'.');
        $end = strpos($html, $to, $start + strlen($from));
        self::assertNotFalse($end, 'The page draws '.$to.' after '.$from.'.');

        return substr($html, $start, $end - $start);
    }
}
