<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\Http\Controllers\Admin\Money\Accounts\ShowAccount;
use App\Http\Controllers\Admin\Money\Accounts\ShowPayoutOrder;
use App\Http\Controllers\Admin\Money\Billing\PayerBillingReader;
use App\Http\Controllers\Admin\Money\DiscountCodes\ShowDiscountCode;
use App\Http\Controllers\Admin\Money\Disputes\ShowDispute;
use App\Http\Controllers\Admin\Money\Invoices\ShowInvoice;
use App\Http\Controllers\Admin\Money\Payments\ShowCharge;
use App\Http\Controllers\Admin\Money\Payments\ShowPayment;
use App\Http\Controllers\Admin\Money\Payments\ShowRefundOrder;
use App\Http\Controllers\Admin\Money\Recovery\ShowRecoveryCase;
use App\Http\Controllers\Admin\Money\Taxes\ShowTaxTable;
use App\Http\Middleware\AnswerModal;
use App\Support\Admin\Lists\ListBar;
use App\Support\Kit\NoPermission;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\BillingAnswers as B;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\InPlace;

/**
 * The admin's money pages act in place (docs/codingStandards.md, Pages: a press acts in place;
 * public/assets/parts.js), with the client faked. Each press and each modal of the payments, invoices,
 * refunds, payouts, charges, accounts, billing, discount codes, disputes, recovery cases and the tax
 * table is sent as the script sends it, naming its parts: a press that moves money is answered once,
 * with the page it was made on to redraw, or the page it leads on to, and the page read for its parts
 * draws each part with the new state and the sentence as the notice. A press the API asks a
 * reauthentication of is answered with its page, which draws the dialog that confirms it is you, and is
 * sent once. A refusal is drawn inside the part, beside the control pressed, and a control the person
 * lacks the permission for is drawn disabled inside its part. A press made on a list comes back to the
 * list as the person had it, and never to an address of another site.
 */
final class MoneyInPlaceTest extends AdminScreenTestCase
{
    /** Everything the treasurer does on these pages. */
    private const array TREASURER = [
        'money.charge.view', 'money.refundOrder.view', 'money.payment.view', 'money.charge.view', 'money.refundOrder.view', 'money.refundOrder.create', 'money.payment.edit', 'money.refund.create', 'money.refundOrder.confirm', 'money.refundOrder.settle', 'money.creditPayoutOrder.create', 'money.creditPayoutOrder.confirm', 'money.creditPayoutOrder.view', 'money.payment.releaseCredit', 'money.charge.settle', 'money.dispute.view', 'money.dispute.edit',
        'money.invoice.view', 'money.invoice.view', 'money.invoice.create', 'money.invoiceAdjustment.create', 'money.invoice.pay', 'money.checkout.create', 'money.payment.create', 'money.account.view',
        'money.billingRun.view', 'money.account.chargeDue', 'money.membershipRenewal.delete', 'money.membershipRenewal.edit', 'members.person.view', 'members.personPhoto.view', 'money.discountCode.view', 'money.discountCodeClaim.view', 'money.discountCode.create', 'money.discountCode.edit', 'money.discountCodeClaim.delete',
        'money.recoveryCase.view', 'money.recoveryCase.view', 'money.graceExtension.delete', 'money.graceExtension.edit', 'money.recoveryCase.close', 'money.recoveryCase.edit', 'money.recoveryCase.hold', 'money.recoveryCase.release', 'money.recoveryCase.edit', 'money.taxTable.view', 'money.taxClass.edit', 'members.item.create', 'members.item.edit',
    ];

    /** This frontend's origin, as the tests' requests give it. */
    private const string HERE = 'http://localhost';

    public function test_keep_it_as_credit_is_sent_once_and_redraws_the_payment_in_place(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = self::HERE.'/admin/payments/'.A::id('payment');
        $path = '/api/v1/payments/'.A::id('payment').'/releaseCredit';
        $this->api->answer('POST', $path, 200, M::payment('payment'));
        $this->api->answer('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', ['leftAsCredit' => M::money(2000)]));

        $html = $this->pressed('POST', $page.'/creditRelease', ['etag' => '"rTestTag"', 'reason' => 'Keep it for the next term.', 'idempotencyKey' => str_repeat('a', 32)], ShowPayment::ACTS, $page);

        $this->assertCount(1, $this->api->callsTo('POST', $path), 'The press is sent once.');
        $this->assertSame(str_repeat('a', 32), $this->api->callsTo('POST', $path)[0]['headers']['Idempotency-Key']);
        $parts = InPlace::parts($html, ShowPayment::ACTS);
        $this->assertStringNotContainsString('data-testid="awaitingDecision"', $parts['paymentActs']);
        $this->assertStringContainsString('data-testid="glanceCredit"><a href="#paymentSummary">$20.00</a>', $parts['paymentGlanceSummary']);
        $this->assertNotice($html, 'The money is kept as credit. Sample Payer spends it on the next invoice they owe.');
    }

    public function test_a_press_the_api_asks_a_reauthentication_of_is_sent_once_and_its_page_draws_the_dialog(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = self::HERE.'/admin/payments/'.A::id('payment');
        $path = '/api/v1/payments/'.A::id('payment').'/releaseCredit';
        $this->api->answer('POST', $path, 403, A::refusal('reauthenticationNeeded', 'Prove it is you first.'));
        $this->api->answer('POST', '/api/v1/frontendReauthentications', 200, A::begunReauthentication());
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', ['awaitingDecision' => true, 'leftAsCredit' => M::money(2000)]));

        $this->call('POST', $page.'/creditRelease', ['etag' => '"rTestTag"', 'reason' => 'Keep it.', 'idempotencyKey' => str_repeat('b', 32)], [], [], InPlace::pressed(ShowPayment::ACTS, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, '/admin/payments/'.A::id('payment'));
        $html = (string) $this->get($page, InPlace::read(ShowPayment::ACTS))->assertOk()->getContent();

        $this->assertCount(1, $this->api->callsTo('POST', $path), 'Only the refused call was made.');
        $this->assertMatchesRegularExpression('/<dialog\b[^>]*\sdata-mh-confirm[\s>]/', $html, 'The page read draws the dialog, so the script loads it whole.');
        $this->assertStringNotContainsString('data-testid="done"', $html, 'Nothing says it went through.');
    }

    public function test_checking_a_charge_redraws_what_waits_on_the_payment_and_a_refusal_stands_beside_its_field(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = self::HERE.'/admin/payments/'.A::id('payment');
        $path = '/api/v1/payments/'.A::id('payment').'/companyReference';
        $matched = M::payment('payment', ['broughtByImport' => true, 'companyReference' => 'ch_sampleCharge01']);
        $this->api->answer('PUT', $path, 200, $matched);
        $this->api->answer('GET', '/api/v1/payments/'.A::id('payment'), 200, $matched);
        $this->api->answer('PUT', $path, 422, A::refusal('chargeNotMatched', 'That charge is for $45.00, and this payment is $50.00.'));
        $this->api->answer('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', ['broughtByImport' => true]));

        $html = $this->pressed('POST', $page.'/companyReference', ['etag' => '"rTestTag"', 'companyReference' => 'ch_sampleCharge01'], ShowPayment::ACTS, $page);

        $this->assertStringContainsString('data-testid="companyReferenceMatched"', InPlace::part($html, 'paymentFacts'));
        $this->assertStringContainsString('data-testid="refund">Refund</a>', InPlace::part($html, 'paymentHead'));
        $this->assertNotice($html, 'The charge matches this payment, so it can be refunded from here.');

        $refused = $this->call('POST', $page.'/companyReference', ['etag' => '"rTestTag"', 'companyReference' => 'ch_other'], [], [], InPlace::pressed(ShowPayment::ACTS, $page));
        $refused->assertRedirect($page);
        $acts = InPlace::part((string) $this->get($page, InPlace::read(ShowPayment::ACTS))->getContent(), 'paymentFacts');
        $this->assertStringContainsString('That charge is for $45.00, and this payment is $50.00.', $acts);
    }

    public function test_a_refund_ordered_in_the_modal_leads_on_to_its_confirmation_and_one_recorded_outside_redraws_the_payment(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = self::HERE.'/admin/payments/'.A::id('payment');
        $this->api->answer('POST', '/api/v1/payments/'.A::id('payment').'/refundOrders', 201, M::refundOrder('order'));
        $this->api->answer('POST', '/api/v1/payments/'.A::id('payment').'/refunds', 201, M::refund('refund', 5000));
        $this->api->answer('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', ['refunds' => [M::refund('refund', 5000)], 'refunded' => M::money(5000)]));

        $this->call('POST', $page.'/refundOrders', ['amount' => '50', 'reason' => 'Moved away.', 'currency' => 'USD', 'lines' => [A::id('line') => '50.00'], 'idempotencyKey' => str_repeat('c', 32)], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::HERE.'/admin/refundOrders/'.A::id('order').'?from='.rawurlencode('/admin/payments/'.A::id('payment')));
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/refundOrders/'.A::id('order').'/confirm'), 'Ordering confirms nothing.');

        $html = $this->savedInModal($page.'/outsideRefunds', ['amount' => '50.00', 'givenBackOn' => '2030-01-14', 'reason' => 'Given back in cash.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('d', 32)], $page, ShowPayment::HEAD);

        $parts = InPlace::parts($html, ShowPayment::HEAD);
        $this->assertStringNotContainsString('data-testid="recordOutsideRefund"', $parts['paymentHead'], 'Nothing is left to give back.');
        $this->assertStringContainsString('data-testid="refundRow"', $parts['paymentFacts']);
        $this->assertNotice($html, 'The refund made outside the system is recorded.');
    }

    public function test_confirming_a_refund_is_sent_once_and_redraws_where_it_stands(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = self::HERE.'/admin/refundOrders/'.A::id('order');
        $path = '/api/v1/refundOrders/'.A::id('order').'/confirm';
        $this->api->answer('POST', $path, 202, M::refundOrder('order', ['state' => 'ordered']));
        $this->api->answer('GET', '/api/v1/refundOrders/'.A::id('order'), 200, M::refundOrder('order', ['state' => 'ordered', 'confirmedAt' => A::MOMENT]));
        $this->api->answer('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));

        $html = $this->pressed('POST', $page.'/confirmation', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('e', 32)], ShowRefundOrder::ACTS, $page);

        $this->assertCount(1, $this->api->callsTo('POST', $path), 'The press is sent once.');
        $parts = InPlace::parts($html, ShowRefundOrder::ACTS);
        $this->assertStringContainsString('data-testid="underWay"', $parts['refundActs']);
        $this->assertStringNotContainsString('data-testid="confirmRefund"', $parts['refundActs']);
        $this->assertNotice($html, 'The refund is confirmed. The payment company now refunds the money, and this page says when it has.');
    }

    public function test_a_refund_and_a_charge_settled_by_hand_in_the_modal_redraw_their_pages(): void
    {
        $this->signInHolding(self::TREASURER);
        $refundPage = self::HERE.'/admin/refundOrders/'.A::id('order');
        $this->api->answer('POST', '/api/v1/refundOrders/'.A::id('order').'/settle', 200, M::refundOrder('order', ['state' => 'failed', 'failureReason' => 'companyFault']));
        $this->api->answer('GET', '/api/v1/refundOrders/'.A::id('order'), 200, M::refundOrder('order', ['state' => 'failed', 'failureReason' => 'companyFault']));
        $this->api->answer('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));

        $html = $this->savedInModal($refundPage.'/handSettlement', ['etag' => '"rTestTag"', 'outcome' => 'notGivenBack', 'idempotencyKey' => str_repeat('f', 32)], $refundPage, ShowRefundOrder::HEAD);

        $this->assertStringContainsString('data-testid="failure"', InPlace::part($html, 'refundActs'));
        $this->assertStringContainsString('data-mh-notice', $html);

        $chargePage = self::HERE.'/admin/charges/'.A::id('charge');
        $this->api->answer('POST', '/api/v1/charges/'.A::id('charge').'/settle', 200, M::charge('charge'));
        $this->api->answer('GET', '/api/v1/charges/'.A::id('charge'), 200, M::charge('charge'));

        $html = $this->savedInModal($chargePage.'/handSettlement', ['etag' => '"rTestTag"', 'outcome' => 'taken', 'companyReference' => 'ch_123', 'takenOn' => '2030-01-14', 'idempotencyKey' => str_repeat('g', 32)], $chargePage, ShowCharge::HEAD);

        $parts = InPlace::parts($html, ShowCharge::HEAD);
        $this->assertStringNotContainsString('data-testid="settleCharge"', $parts['chargeHead']);
        $this->assertStringContainsString('data-testid="paymentLink"', $parts['chargeFacts']);
        $this->assertNotice($html, 'The charge is recorded as paid, and its payment is on the ledger.');
    }

    public function test_charging_the_saved_card_is_sent_once_and_leads_on_to_the_charge_and_a_refusal_stands_beside_its_box(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = self::HERE.'/admin/invoices/'.A::id('invoice');
        $path = '/api/v1/invoices/'.A::id('invoice').'/pay';
        $this->api->answer('POST', $path, 202, ['charge' => M::charge('charge', ['state' => 'ordered', 'settledAt' => null, 'paymentId' => null]), 'creditApplied' => M::money(0)]);
        $this->api->answer('POST', $path, 403, A::refusal('permissionMissing', 'Your role charges saved cards for membership only.', permission: 'money.invoice.pay'));
        $this->api->fallback('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));

        $this->call('POST', $page.'/charge', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('h', 32), 'shown' => '1800 USD'], [], [], InPlace::pressed(ShowInvoice::CHARGE, $page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::HERE.'/admin/charges/'.A::id('charge').'?from='.rawurlencode('/admin/invoices/'.A::id('invoice')));
        $this->assertCount(1, $this->api->callsTo('POST', $path), 'The press is sent once.');

        $this->call('POST', $page.'/charge', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('i', 32), 'shown' => '1800 USD'], [], [], InPlace::pressed(ShowInvoice::CHARGE, $page))->assertRedirect($page);
        $charge = InPlace::part((string) $this->get($page, InPlace::read(ShowInvoice::CHARGE))->getContent(), 'invoiceHead');
        $this->assertStringContainsString('Your role charges saved cards for membership only.', $charge);
        $this->assertStringContainsString('data-mh-confirm-action-opens', $charge, 'Its box in More opens again, the refusal inside it.');
    }

    public function test_a_payment_recorded_and_a_line_adjusted_in_the_modal_redraw_the_invoice(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = self::HERE.'/admin/invoices/'.A::id('invoice');
        $paid = M::invoice('invoice', ['state' => 'paid', 'paid' => M::money(1500), 'owed' => M::money(0)]);
        $this->api->answer('POST', '/api/v1/invoices/'.A::id('invoice').'/payments', 201, M::payment('recorded', ['method' => 'check']));
        $this->api->answer('POST', '/api/v1/invoices/'.A::id('invoice').'/adjustments', 201, M::adjustment('adjustment', 'invoice', 'line', 'waive', 500));
        $this->api->answer('GET', '/api/v1/invoices/'.A::id('invoice'), 200, $paid);
        $this->api->answer('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));

        $html = $this->savedInModal($page.'/outsidePayments', ['method' => 'check', 'amount' => '15.00', 'receivedOn' => '2030-01-14', 'currency' => 'USD', 'idempotencyKey' => str_repeat('j', 32)], $page, ShowInvoice::HEAD);

        $parts = InPlace::parts($html, ShowInvoice::HEAD);
        $this->assertStringNotContainsString('data-testid="recordPayment"', $parts['invoiceHead']);
        $this->assertStringNotContainsString('data-testid="chargeForm"', $parts['invoiceHead']);
        $this->assertNotice($html, 'Payment P-RECORD is recorded. Sample Payer is told of it.');

        $html = $this->savedInModal($page.'/lines/'.A::id('line').'/adjustments', ['type' => 'void', 'amount' => '15', 'reason' => 'Charged twice.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('k', 32)], $page, ShowInvoice::FACTS);

        $this->assertStringContainsString('data-testid="adjustLine"', InPlace::part($html, 'invoiceFacts'));
        $this->assertNotice($html, 'The amount is voided.');
    }

    public function test_confirming_a_payout_is_sent_once_and_redraws_the_order(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = self::HERE.'/admin/creditPayouts/'.A::id('order');
        $path = '/api/v1/creditPayoutOrders/'.A::id('order').'/confirm';
        $confirmed = M::payoutOrder('order', ['state' => 'confirmed', 'confirmedAt' => A::MOMENT]);
        $this->api->answer('POST', $path, 201, $confirmed);
        $this->api->answer('GET', '/api/v1/creditPayoutOrders/'.A::id('order'), 200, $confirmed);

        $html = $this->pressed('POST', $page.'/confirmation', ['idempotencyKey' => str_repeat('l', 32)], ShowPayoutOrder::ACTS, $page);

        $this->assertCount(1, $this->api->callsTo('POST', $path), 'The press is sent once.');
        $parts = InPlace::parts($html, ShowPayoutOrder::ACTS);
        $this->assertStringNotContainsString('data-testid="confirmPayout"', $parts['payoutActs']);
        $this->assertStringContainsString('data-testid="payoutState">Paid out', $parts['payoutHead']);
        $this->assertNotice($html, 'The payout is confirmed, and Sample Payer&#039;s credit is spent by $20.00.');
    }

    public function test_each_modal_of_the_account_leads_on_to_what_it_made(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = self::HERE.'/admin/people/'.A::id('payer').'/account';
        $this->api->answer('POST', '/api/v1/invoices', 201, M::invoice('raised'));
        $this->api->answer('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $this->api->answer('GET', '/api/v1/people/'.A::id('payer').'/account', 200, M::account(2000));
        $this->api->answer('POST', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders', 201, M::payoutOrder('order'));

        $this->call('POST', self::HERE.'/admin/people/'.A::id('payer').'/invoices', ['lines' => [['type' => 'fee', 'words' => 'A replaced saw blade', 'amount' => '10']], 'reason' => 'A blade broken in use.', 'currency' => 'USD'], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::HERE.'/admin/invoices/'.A::id('raised').'?from='.rawurlencode('/admin/people/'.A::id('payer').'/account'));
        $this->call('POST', self::HERE.'/admin/people/'.A::id('payer').'/creditPayouts', ['amount' => '20', 'method' => 'check', 'currency' => 'USD', 'idempotencyKey' => str_repeat('m', 32)], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::HERE.'/admin/creditPayouts/'.A::id('order').'?from='.rawurlencode('/admin/people/'.A::id('payer').'/account'));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders'), 'Ordering is sent once.');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/creditPayoutOrders/'.A::id('order').'/confirm'), 'Ordering spends nothing.');
        $this->assertSame('accountHead accountSummary', ShowAccount::HEAD);
    }

    public function test_billing_by_invoice_redraws_the_row_and_a_refusal_stands_in_the_row_it_is_about(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = self::HERE.'/admin/people/'.A::id('payer');
        $action = $page.'/billing/memberships/'.A::id('membership').'/byInvoice';
        $path = '/api/v1/memberships/'.A::id('membership').'/renewalByInvoice';
        $this->api->answer('PUT', $path, 200, B::membership());
        $this->api->answer('PUT', $path, 403, A::refusal('permissionMissing', 'You may not run billing. Ask for a role that holds the permission.', permission: 'money.membershipRenewal.edit'));
        $this->scriptPayer([B::billedThing(['renewsByInvoice' => true])]);

        $html = $this->pressed('POST', $action, ['etag' => '"rTestTag"'], PayerBillingReader::BILLED, $page, $page.'#billing');

        $billed = InPlace::part($html, 'billedList');
        $this->assertStringContainsString('Invoice, paid by hand', $billed);
        $this->assertMatchesRegularExpression('/<details class="mh-confirm-action"[^>]*data-testid="chargeSavedMethod"/', $billed, 'Charging the saved method again keeps its "are you sure".');
        $this->assertNotice($html, 'The membership is billed by invoice from its next billing day.');

        $this->call('POST', $action, ['etag' => '"rTestTag"'], [], [], InPlace::pressed(PayerBillingReader::BILLED, $page))->assertRedirect($page.'#billing');
        $row = InPlace::part((string) $this->get($page, InPlace::read(PayerBillingReader::BILLED))->getContent(), 'billedList');
        $this->assertMatchesRegularExpression('/data-testid="billedThing".*You may not run billing\. Ask for a role that holds the permission\./s', $row, 'The refusal stands in the row.');
    }

    public function test_charging_the_saved_method_again_and_resuming_a_renewal_redraw_what_is_billed(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = self::HERE.'/admin/people/'.A::id('payer');
        $this->api->answer('DELETE', '/api/v1/memberships/'.A::id('membership').'/renewalByInvoice', 200, B::membership());
        $this->api->answer('DELETE', '/api/v1/memberships/'.A::id('membership').'/renewalHold', 200, B::membership());
        $this->scriptPayer([B::billedThing()]);

        $html = $this->pressed('POST', $page.'/billing/memberships/'.A::id('membership').'/bySavedMethod', ['etag' => '"rTestTag"'], PayerBillingReader::BILLED, $page, $page.'#billing');
        $this->assertStringContainsString('Saved payment method', InPlace::part($html, 'billedList'));
        $this->assertStringContainsString('<button type="submit" class="btn btn-outline-primary btn-sm" data-testid="billByInvoice">Bill by invoice</button>', InPlace::part($html, 'billedList'), 'Bill by invoice acts on the first press.');
        $this->assertNotice($html, 'The membership is charged to the saved payment method from its next billing day.');

        $html = $this->pressed('POST', $page.'/billing/memberships/'.A::id('membership').'/resume', ['etag' => '"rTestTag"'], PayerBillingReader::BILLED, $page, $page.'#billing');
        $this->assertCount(1, $this->api->callsTo('DELETE', '/api/v1/memberships/'.A::id('membership').'/renewalHold'), 'The press is sent once.');
        $this->assertNotice($html, 'Renewal is back on. The next term is billed at the next billing run.');
    }

    public function test_ending_a_code_and_saving_its_page_redraw_its_head_and_its_form(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = self::HERE.'/admin/discountCodes/'.A::id('code');
        $path = '/api/v1/discountCodes/'.A::id('code');
        $this->api->answer('PATCH', $path, 200, B::discountCode('code', ['endedAt' => A::MOMENT]));
        $this->api->answer('GET', $path, 200, ['etag' => '"r3a2adc459e2bc2c71ca610d9aaabfe55"', ...B::discountCode('code', ['endedAt' => A::MOMENT]), 'claims' => []]);
        $this->api->fallback('GET', $path.'/claims', 200, A::list([]));

        $html = $this->pressed('POST', $page.'/end', ['etag' => '"rTestTag"'], ShowDiscountCode::DETAILS, $page);

        $parts = InPlace::parts($html, ShowDiscountCode::DETAILS);
        $this->assertStringNotContainsString('data-testid="endCode"', $parts['codeHead']);
        $this->assertStringContainsString('data-testid="endedAt"', $parts['codeDetails']);
        $this->assertStringContainsString('data-testid="codeForm"', $parts['codeDetails'], 'The form is drawn again from the code as it now stands.');
        $this->assertNotice($html, 'The code SAMPLE-CODE is ended. Nobody can use it from now on.');

        // The save reads the code as the end left it, then the page reads it as the save left it.
        $this->api->answer('PATCH', $path, 200, B::discountCode('code', ['usesAllowed' => null]));
        $this->api->answer('GET', $path, 200, ['etag' => '"r6c67224aa28af7ef3f4d8b6ca96df3b9"', ...B::discountCode('code', ['usesAllowed' => null]), 'claims' => []]);
        $html = $this->pressed('PATCH', $page, ['etag' => '"r34fe921003864d9c64197d3beda3c039"', 'words' => 'Sample discount', 'usesAllowed' => '', 'usesPerPerson' => '1', 'startsOn' => '2000-01-01', 'endsOn' => ''], ShowDiscountCode::DETAILS, $page);

        $this->assertStringContainsString('Used 3 times of no limit.', InPlace::part($html, 'codeDetails'));
        $this->assertNotice($html, 'The code SAMPLE-CODE is saved.');
    }

    public function test_a_code_created_on_its_page_leads_on_to_the_codes_page(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('POST', '/api/v1/discountCodes', 201, B::discountCode('new'));

        $this->post(self::HERE.'/admin/discountCodes', ['code' => 'sample-code', 'words' => 'Sample discount', 'off' => 'amount', 'amountOff' => '10.00', 'usesAllowed' => '', 'usesPerPerson' => '', 'startsOn' => '2000-01-01', 'endsOn' => ''])
            ->assertRedirect(self::HERE.'/admin/discountCodes/'.A::id('new'));
    }

    public function test_releasing_a_claim_on_the_codes_page_redraws_its_claims_and_its_uses(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = self::HERE.'/admin/discountCodes/'.A::id('code');
        $this->api->answer('DELETE', '/api/v1/discountCodeClaims/'.A::id('claim'), 200, B::claim('claim', ['counts' => false, 'releasedAt' => A::MOMENT]));
        $this->api->answer('GET', '/api/v1/discountCodes/'.A::id('code'), 200, ['etag' => '"re74e277e225129d21d8a436c7ea8ce36"', ...B::discountCode('code', ['uses' => 2]), 'claims' => [B::claim('claim', ['counts' => false, 'releasedAt' => A::MOMENT])]]);
        $this->api->answer('GET', '/api/v1/discountCodes/'.A::id('code').'/claims', 200, A::list([B::claim('claim', ['counts' => false, 'releasedAt' => A::MOMENT])]));

        $html = $this->pressed('POST', $page.'/claims/'.A::id('claim').'/release', ['etag' => '"rTestTag"'], ShowDiscountCode::CLAIMS, $page);

        $parts = InPlace::parts($html, ShowDiscountCode::CLAIMS);
        $this->assertStringContainsString('Released', $parts[ListBar::RESULTS]);
        $this->assertStringNotContainsString('data-testid="releaseClaim"', $parts[ListBar::RESULTS]);
        $this->assertStringContainsString('Used 2 times of 10.', $parts['codeUses']);
        $this->assertArrayNotHasKey('codeDetails', $parts, 'A claim released leaves the form as it was typed.');
        $this->assertNotice($html, 'The use is released. It no longer counts against the code&#039;s limits.');
    }

    public function test_releasing_a_claim_comes_back_to_the_list_of_claims_as_it_was_and_never_to_another_site(): void
    {
        $this->signInHolding(self::TREASURER);
        $claims = self::HERE.'/admin/discountCodes/'.A::id('code');
        $action = self::HERE.'/admin/discountCodes/'.A::id('code').'/claims/'.A::id('claim').'/release';
        $this->api->fallback('DELETE', '/api/v1/discountCodeClaims/'.A::id('claim'), 200, B::claim('claim', ['counts' => false, 'releasedAt' => A::MOMENT]));
        $this->api->answer('GET', '/api/v1/discountCodes/'.A::id('code'), 200, ['etag' => '"r77f07b2b1be54a01401afd32a2269368"', ...B::discountCode('code'), 'claims' => []]);
        $this->api->answer('GET', '/api/v1/discountCodes/'.A::id('code').'/claims', 200, A::list([B::claim('claim', ['counts' => false, 'releasedAt' => A::MOMENT])]));

        $this->call('POST', $action, ['etag' => '"rTestTag"'], [], [], InPlace::pressed(ListBar::RESULTS, $claims.'?orderReference=ORDER-1'))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $claims.'?orderReference=ORDER-1');
        $html = (string) $this->get($claims.'?orderReference=ORDER-1', InPlace::read(ListBar::RESULTS))->assertOk()->getContent();
        $this->assertStringContainsString('Released', InPlace::part($html, ListBar::RESULTS));
        $this->assertNotice($html, 'The use is released. It no longer counts against the code&#039;s limits.');

        $this->call('POST', $action, ['etag' => '"rTestTag"'], [], [], InPlace::pressed(ListBar::RESULTS, 'http://elsewhere.example/admin/discountCodes/'.A::id('code').'?orderReference=ORDER-1'))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::HERE.'/admin/discountCodes/'.A::id('code'));
        $this->call('POST', $action, ['etag' => '"rTestTag"'], [], [], InPlace::pressed(ListBar::RESULTS, self::HERE.'/admin/discountCodes/'.A::id('other')))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::HERE.'/admin/discountCodes/'.A::id('code'));
    }

    public function test_a_note_added_to_a_dispute_redraws_the_notes_and_a_chargeback_leads_on_to_the_payment(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = self::HERE.'/admin/disputes/'.A::id('dispute');
        $noted = M::dispute('dispute', ['notes' => [['id' => A::id('note'), 'etag' => '"r3e4a9f289f17c39de1e86b816dd51643"', 'words' => 'Called the payer.', 'writtenAt' => A::MOMENT, 'writtenByPersonId' => null]]]);
        $this->api->answer('POST', '/api/v1/disputes/'.A::id('dispute').'/notes', 201, $noted);
        $this->api->answer('GET', '/api/v1/disputes/'.A::id('dispute'), 200, $noted);
        $this->api->answer('POST', '/api/v1/payments/'.A::id('payment').'/refunds', 201, M::refund('refund', 5000, 'dispute'));

        $html = $this->pressed('POST', $page.'/notes', ['words' => 'Called the payer.', 'idempotencyKey' => str_repeat('n', 32)], ShowDispute::NOTES, $page);

        $this->assertStringContainsString('Called the payer.', InPlace::part($html, 'disputeNotes'));
        $this->assertNotice($html, 'The note is added.');

        $this->call('POST', self::HERE.'/admin/payments/'.A::id('payment').'/outsideRefunds', ['amount' => '50.00', 'givenBackOn' => '2030-01-14', 'reason' => 'The bank took it back.', 'disputeId' => A::id('dispute'), 'currency' => 'USD', 'idempotencyKey' => str_repeat('o', 32)], [], [], InPlace::fromModal($page))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::HERE.'/admin/payments/'.A::id('payment'));
        $this->assertSame('disputeHead', ShowDispute::HEAD);
    }

    public function test_a_reminder_and_a_release_on_the_case_redraw_its_parts_and_a_refusal_stands_under_the_head(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = self::HERE.'/admin/recoveryCases/'.A::id('case');
        $this->api->answer('POST', '/api/v1/recoveryCases/'.A::id('case').'/sendReminder', 202, self::workedCase());
        $this->api->answer('POST', '/api/v1/recoveryCases/'.A::id('case').'/release', 409, A::refusal('caseNotOpen', 'This case is ended, so it has no hold to release.'));
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::workedCase(['included' => ['messages' => A::list([self::message()]), 'notes' => A::list([])]]));
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::workedCase(['hold' => self::hold(), 'included' => ['messages' => A::list([]), 'notes' => A::list([])]]));

        $html = $this->pressed('POST', $page.'/reminders', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('p', 32)], ShowRecoveryCase::HEAD, $page);

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/recoveryCases/'.A::id('case').'/sendReminder'), 'The press is sent once.');
        $this->assertStringContainsString('data-testid="caseMessage"', InPlace::parts($html, ShowRecoveryCase::HEAD)['messagesList']);
        $this->assertNotice($html, 'A reminder is on its way to Sample Payer, with a new link.');

        $this->call('DELETE', $page.'/hold', ['etag' => '"rTestTag"'], [], [], InPlace::pressed(ShowRecoveryCase::HEAD, $page))->assertRedirect($page);
        $head = InPlace::part((string) $this->get($page, InPlace::read(ShowRecoveryCase::HEAD))->getContent(), 'caseHead');
        $this->assertStringContainsString('This case is ended, so it has no hold to release.', $head);
    }

    public function test_a_note_hold_close_and_contact_on_the_case_redraw_it_in_place(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = self::HERE.'/admin/recoveryCases/'.A::id('case');
        $read = '/api/v1/recoveryCases/'.A::id('case');
        $this->api->answer('POST', $read.'/notes', 201, self::note());
        $this->api->answer('POST', $read.'/notes', 201, self::note(['contact' => true]));
        $this->api->answer('POST', $read.'/hold', 200, self::workedCase());
        $this->api->answer('POST', $read.'/close', 200, B::recoveryCase('case', ['standing' => 'ended', 'closedAt' => A::MOMENT]));
        $this->api->answer('GET', $read, 200, self::workedCase(['included' => ['messages' => A::list([]), 'notes' => A::list([self::note()])]]));
        $this->api->answer('GET', $read, 200, self::workedCase(['hold' => self::hold()]));
        $this->api->answer('GET', $read, 200, self::workedCase());
        $this->api->answer('GET', $read, 200, B::recoveryCase('case', ['standing' => 'ended', 'closedAt' => A::MOMENT]));

        $html = $this->pressed('POST', $page.'/notes', ['form' => 'addNote', 'words' => 'Called them.', 'idempotencyKey' => str_repeat('q', 32)], ShowRecoveryCase::NOTES, $page);
        $this->assertStringContainsString('data-testid="caseNote"', InPlace::part($html, 'notesList'));
        $this->assertNotice($html, 'The note is added.');

        $html = $this->savedInModal($page.'/hold', ['_method' => 'PUT', 'reason' => 'Lost their job.', 'etag' => '"rTestTag"'], $page, ShowRecoveryCase::HEAD);
        $this->assertStringContainsString('data-testid="releaseHold"', InPlace::part($html, 'caseHead'));
        $this->assertStringContainsString('Lost their job.', InPlace::part($html, 'caseSummary'));
        $this->assertNotice($html, 'The case is on hold. No message or retry follows until it is released.');

        $html = $this->savedInModal($page.'/notes', ['form' => 'logContact', 'words' => 'Texted them.', 'idempotencyKey' => str_repeat('r', 32)], $page, ShowRecoveryCase::HEAD);
        $this->assertNotice($html, 'The contact is logged.');

        $html = $this->savedInModal($page.'/closure', ['reason' => 'Moved away.', 'etag' => '"rTestTag"'], $page, ShowRecoveryCase::HEAD);
        $parts = InPlace::parts($html, ShowRecoveryCase::HEAD);
        $this->assertStringNotContainsString('data-testid="closeCase"', $parts['caseHead']);
        $this->assertStringContainsString('data-testid="closedAt"', $parts['caseSummary']);
        $this->assertSame('', trim(strip_tags($parts['messagesList'])), 'A list the person is not given is drawn empty.');
    }

    public function test_a_reminder_and_a_contact_on_the_board_come_back_to_it_as_it_was_and_a_refusal_stands_in_the_row(): void
    {
        $this->signInHolding(self::TREASURER);
        $board = self::HERE.'/admin/recoveryCases?standing=withAdmins';
        $path = '/api/v1/recoveryCases/'.A::id('case').'/sendReminder';
        $this->api->fallback('GET', '/api/v1/recoveryCases', 200, A::list([self::workedCase()]));
        $this->api->answer('POST', $path, 202, self::workedCase());
        $this->api->answer('POST', $path, 409, A::refusal('caseNotOpen', 'This case is on hold. Release it first.'));
        $this->api->answer('POST', '/api/v1/recoveryCases/'.A::id('case').'/notes', 201, self::note(['contact' => true]));

        $this->call('POST', self::HERE.'/admin/recoveryCases/'.A::id('case').'/reminders', ['idempotencyKey' => str_repeat('s', 32), 'return' => 'board'], [], [], InPlace::pressed(ListBar::RESULTS, $board))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $board);
        $html = (string) $this->get($board, InPlace::read(ListBar::RESULTS))->assertOk()->getContent();
        $this->assertStringContainsString('data-testid="caseRow"', InPlace::part($html, ListBar::RESULTS));
        $this->assertNotice($html, 'A reminder is on its way to Sample Payer, with a new link.');
        $this->assertSame(['withAdmins'], [$this->api->callsTo('GET', '/api/v1/recoveryCases')[0]['query']['standing'] ?? null], 'The board is read as the person had it.');

        $this->call('POST', self::HERE.'/admin/recoveryCases/'.A::id('case').'/reminders', ['idempotencyKey' => str_repeat('t', 32), 'return' => 'board'], [], [], InPlace::pressed(ListBar::RESULTS, $board))->assertRedirect($board);
        $row = InPlace::part((string) $this->get($board, InPlace::read(ListBar::RESULTS))->getContent(), ListBar::RESULTS);
        $this->assertMatchesRegularExpression('/data-testid="caseRow".*This case is on hold\. Release it first\./s', $row, 'The refusal stands in the row.');

        $this->call('POST', self::HERE.'/admin/recoveryCases/'.A::id('case').'/notes', ['form' => 'logContact', 'return' => 'board', 'words' => 'Texted them.', 'idempotencyKey' => str_repeat('u', 32)], [], [], InPlace::fromModal($board))
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $board);
    }

    public function test_a_reminder_sent_in_place_from_the_board_with_no_referer_leads_to_the_case_with_the_board_as_its_way_back_and_never_redraws_another_view(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('POST', '/api/v1/recoveryCases/'.A::id('case').'/sendReminder', 202, self::workedCase());
        $press = ['idempotencyKey' => str_repeat('v', 32), 'return' => 'board'];
        $headers = InPlace::pressed(ListBar::RESULTS, self::HERE.'/admin/recoveryCases?standing=withAdmins');
        unset($headers['HTTP_REFERER']);

        $this->call('POST', self::HERE.'/admin/recoveryCases/'.A::id('case').'/reminders', $press, [], [], $headers)
            ->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, self::HERE.'/admin/recoveryCases/'.A::id('case').'?from=%2Fadmin%2FrecoveryCases');
        $this->post(self::HERE.'/admin/recoveryCases/'.A::id('case').'/reminders', [...$press, 'idempotencyKey' => str_repeat('w', 32)])
            ->assertRedirect(self::HERE.'/admin/recoveryCases?standing=retrying%2CwaitingOnMember%2CwithAdmins&view=built-in-open');
    }

    public function test_each_form_of_the_tax_table_redraws_the_table_in_place(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = self::HERE.'/admin/taxes';
        $this->api->fallback('GET', '/api/v1/taxTable', 200, B::taxTable(['taxed' => true]));
        $this->api->fallback('GET', '/api/v1/items', 200, A::list([B::item('goods')]));
        $this->api->answer('PUT', '/api/v1/taxClasses/goods2', 200, B::taxClass(['key' => 'goods2', 'name' => 'Goods', 'taxes' => []]));
        $this->api->answer('POST', '/api/v1/taxClasses/goods/taxes', 201, ['name' => 'County tax', 'rateMillionths' => 12500, 'startsOn' => '2030-02-01']);
        $this->api->answer('PUT', '/api/v1/lineTypes/materialsFee/taxClass', 200, B::taxTable());
        $this->api->answer('PUT', '/api/v1/items/'.A::id('item').'/taxClass', 200, B::item('goods'));

        $html = $this->savedInModal($page.'/classes', ['etag' => '"rTestTag"', 'name' => 'Goods'], $page, ShowTaxTable::TABLE);
        $this->assertStringContainsString('data-testid="taxedNow"', InPlace::part($html, 'taxTable'));
        $this->assertNotice($html, 'The class Goods is added. It is not taxed until it has a rate and you switch it on.');

        $html = $this->savedInModal($page.'/classes/goods/rates', ['name' => 'County tax', 'rate' => '1.25%', 'startsOn' => '2030-02-01'], $page, ShowTaxTable::TABLE);
        $this->assertNotice($html, 'County tax at 1.25% is added.');

        $this->savedInModal($page.'/lineTypes/materialsFee', ['etag' => '"rTestTag"', 'taxClassKey' => ''], $page, ShowTaxTable::TABLE);
        $this->savedInModal($page.'/items/'.A::id('item'), ['etag' => '"rTestTag"', 'taxClassKey' => 'goods', 'advisedBy' => 'The accountant'], $page, ShowTaxTable::TABLE);
    }

    public function test_a_control_the_person_lacks_the_permission_for_is_drawn_disabled_inside_its_part(): void
    {
        $this->signInHolding(['money.payment.view', 'money.charge.view', 'money.refundOrder.view', 'money.invoice.view', 'money.billingRun.view', 'money.account.view', 'members.person.view', 'members.personPhoto.view', 'money.recoveryCase.view', 'money.taxTable.view']);
        $this->api->answer('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', ['awaitingDecision' => true, 'leftAsCredit' => M::money(2000)]));
        $this->api->answer('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));
        $this->api->answer('GET', '/api/v1/recoveryCases/'.A::id('case'), 200, self::workedCase(['included' => ['messages' => A::list([]), 'notes' => A::list([])]]));
        $this->api->answer('GET', '/api/v1/taxTable', 200, B::taxTable());
        $this->scriptPayer([B::billedThing()]);

        $payment = (string) $this->get('/admin/payments/'.A::id('payment'), InPlace::read(ShowPayment::ACTS))->getContent();
        self::assertDisabledIn(InPlace::part($payment, 'paymentHead'), 'releaseForm');
        self::assertDisabledIn(InPlace::part($payment, 'paymentHead'), 'refund');
        $invoice = (string) $this->get('/admin/invoices/'.A::id('invoice'), InPlace::read(ShowInvoice::CHARGE))->getContent();
        self::assertDisabledIn(InPlace::part($invoice, 'invoiceHead'), 'chargeForm');
        self::assertDisabledIn(InPlace::part($invoice, 'invoiceHead'), 'recordPayment');
        self::assertDisabledIn(InPlace::part($invoice, 'invoiceFacts'), 'adjustLine');
        $billing = (string) $this->get('/admin/people/'.A::id('payer'), InPlace::read(PayerBillingReader::BILLED))->getContent();
        self::assertDisabledIn(InPlace::part($billing, 'billedList'), 'billByInvoice');
        $case = (string) $this->get('/admin/recoveryCases/'.A::id('case'), InPlace::read(ShowRecoveryCase::HEAD))->getContent();
        self::assertDisabledIn(InPlace::part($case, 'caseHead'), 'sendReminder');
        self::assertDisabledIn(InPlace::part($case, 'notesList'), 'addNote');
        $taxes = (string) $this->get('/admin/taxes', InPlace::read(ShowTaxTable::TABLE))->getContent();
        self::assertDisabledIn(InPlace::part($taxes, 'taxTable'), 'editClass');
    }

    /**
     * Send a press as the script sends it from a page, see it answered as a save of that page, and read
     * the page as the script reads it for the parts the press names.
     *
     * @param  string  $method  The form's method.
     * @param  string  $action  Where the form is sent.
     * @param  array<string, mixed>  $input  What the form sends.
     * @param  string  $target  The parts it names.
     * @param  string  $page  The page it is pressed on, whole.
     * @param  ?string  $goes  Where the answer sends the page, at one of its sections; null for the page itself.
     * @return string The page read.
     */
    private function pressed(string $method, string $action, array $input, string $target, string $page, ?string $goes = null): string
    {
        $this->call($method, $action, $input, [], [], InPlace::pressed($target, $page))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $goes ?? $page);

        return (string) $this->get($page, InPlace::read($target))->assertOk()->getContent();
    }

    /**
     * Send a form of the modal over a page, see it answered as a save of the page under it, and read
     * that page as the script reads it for the parts the modal's opener names.
     *
     * @param  string  $action  Where the form is sent.
     * @param  array<string, mixed>  $input  What the form sends.
     * @param  string  $under  The page under the modal, whole.
     * @param  string  $target  The parts the opener names.
     * @return string The page read.
     */
    private function savedInModal(string $action, array $input, string $under, string $target): string
    {
        $this->call('POST', $action, $input, [], [], InPlace::fromModal($under))->assertNoContent()->assertHeader(AnswerModal::GO_HEADER, $under);

        return (string) $this->get($under, InPlace::read($target))->assertOk()->getContent();
    }

    /**
     * Hold that the page read says a sentence as the notice.
     *
     * @param  string  $html  The page read.
     * @param  string  $words  The sentence, as the page draws it.
     */
    private function assertNotice(string $html, string $words): void
    {
        $this->assertStringContainsString('data-mh-notice data-testid="done">'.$words.'</div>', $html);
    }

    /**
     * Hold that a part draws a control disabled, with the kit's sentence.
     *
     * @param  string  $part  The part, whole.
     * @param  string  $testid  The control.
     */
    private static function assertDisabledIn(string $part, string $testid): void
    {
        self::assertMatchesRegularExpression('/<button type="button"[^>]*\sdisabled(="")?\s[^>]*title="'.preg_quote(NoPermission::WORDS, '/').'" data-testid="'.$testid.'"/', $part, $testid.' is drawn disabled in its part.');
    }

    /**
     * Script the payer's person, account and membership reads for their billing page.
     *
     * @param  list<array<string, mixed>>  $things  What is billed to them.
     */
    private function scriptPayer(array $things): void
    {
        $this->api->fallback('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $this->api->fallback('GET', '/api/v1/people/'.A::id('payer').'/account', 200, ['etag' => '"rc797237c9e3bdc3c7ac6504d006e3be5"', ...M::account(), 'things' => $things]);
        $this->api->fallback('GET', '/api/v1/memberships/'.A::id('membership'), 200, B::membership(['termRefunded']));
        foreach (B::payerLists() as $list) {
            $this->api->fallback('GET', $list, 200, A::list([]));
        }
    }

    /**
     * An open case as an admin who works it reads it.
     *
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    private static function workedCase(array $fields = []): array
    {
        return B::recoveryCase('case', [
            'standing' => 'withAdmins',
            'nextStep' => ['type' => 'contact', 'on' => '2030-01-22'],
            'linkOpenedAt' => null,
            'lastMessageAt' => null,
            'lastContactAt' => null,
            'hold' => null,
            ...$fields,
        ]);
    }

    /**
     * A note on the case.
     *
     * @param  array<string, mixed>  $fields  Fields over these.
     * @return array<string, mixed>
     */
    private static function note(array $fields = []): array
    {
        return ['id' => A::id('note'), 'etag' => '"r3e4a9f289f17c39de1e86b816dd51643"', 'words' => 'Called them.', 'contact' => false, 'writtenAt' => A::MOMENT, 'writtenBy' => A::personSummary('writer', 'Sample Treasurer'), ...$fields];
    }

    /**
     * An admin's hold of the case.
     *
     * @return array<string, mixed>
     */
    private static function hold(): array
    {
        return ['reason' => 'Lost their job.', 'heldAt' => A::MOMENT, 'heldBy' => null, 'expectedPaymentOn' => null];
    }

    /**
     * A message the case sent the payer.
     *
     * @return array<string, mixed>
     */
    private static function message(): array
    {
        return ['id' => A::id('message'), 'etag' => '"r00fa115761ef91eef9b169f8e6189cf6"', 'person' => ['id' => 'PersonPersonPersonPe01', 'etag' => '"r01b2c3d4e5f60718293a4b5c6d7e8f90"', 'name' => 'Sample Person'], 'source' => 'system', 'from' => null, 'fromIntegrationKey' => null, 'sender' => null, 'subject' => null, 'createdAt' => '2030-01-01T12:00:00Z', 'eventRegistrationId' => null, 'notificationKey' => 'payment.problem', 'channel' => 'email', 'sentAt' => A::MOMENT, 'state' => 'delivered', 'test' => false, 'broadcast' => null];
    }
}
