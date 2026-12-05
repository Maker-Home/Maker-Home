<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\ApiClient\QueueKey;
use App\Http\Controllers\Admin\Money\Invoices\ChargeInvoice;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\QueueWords;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\InPlace;

/**
 * A payment's, a refund order's and a charge's pages under the record head (docs/design.md ADM-1, PAY-5,
 * PAY-10, PAY-16): each opened from its list steps through it, its neighbors read with the list's own
 * filters; opened from another page of the site it is answered with its own address carrying that page's,
 * and Back alone leads there; opened directly Back alone leads where it always led. None draws Save, and
 * each holds its acts in More, with the key and the tag it sent before. Each press comes back to the page as
 * it was opened, so its way back and its stepping stand.
 */
final class PaymentPagesTest extends AdminScreenTestCase
{
    /** A treasurer: every permission these pages and their presses ask. */
    private const array TREASURER = ['money.charge.view', 'money.refundOrder.view', 'money.payment.view', 'money.refundOrder.create', 'money.payment.edit', 'money.refund.create', 'money.refundOrder.confirm', 'money.refundOrder.settle', 'money.payment.releaseCredit', 'money.charge.settle', 'money.dispute.view', 'money.invoice.view', 'money.account.view', 'members.person.view'];

    public function test_a_payment_opened_from_its_list_steps_through_it_with_the_payer_the_list_holds(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));
        $this->api->answer('GET', '/api/v1/payments/'.A::id('payment').'/neighbors', 200, self::neighbors('P-BEFORE', 'P-AFTER'));
        $list = '/admin/payments?personId='.A::id('payer');
        $kept = ListAddress::FIELD.'='.rawurlencode($list);

        $html = (string) $this->get('/admin/payments/'.A::id('payment').'?'.$kept)->assertOk()->getContent();
        $direct = (string) $this->get('/admin/payments/'.A::id('payment'))->assertOk()->getContent();

        $this->assertSame([['personId' => A::id('payer')]], array_column($this->api->callsTo('GET', '/api/v1/payments/'.A::id('payment').'/neighbors'), 'query'), 'The neighbors are read once, with the payer, and not for a page opened directly.');
        $head = InPlace::part($html, 'paymentHead');
        $this->assertStringContainsString('href="'.e($list).'" title="Back to the list" data-testid="back"', $head);
        $this->assertStringContainsString('href="'.url('/admin/payments/'.A::id('before')).'?'.$kept.'" rel="prev"', $head);
        $this->assertStringContainsString('href="'.url('/admin/payments/'.A::id('after')).'?'.$kept.'" rel="next"', $head);
        $this->assertStringContainsString('Next result: P-AFTER', $head);
        $this->assertStringContainsString('data-testid="place">2 of 3</span>', $head);
        $alone = InPlace::part($direct, 'paymentHead');
        $this->assertStringContainsString('href="http://localhost/admin/payments" title="Back to Payments" data-testid="back"', $alone);
        $this->assertStringNotContainsString('data-testid="place"', $alone);
    }

    public function test_a_payment_stands_under_the_head_with_its_acts_in_more_no_save_and_two_sections(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));

        $html = (string) $this->get('/admin/payments/'.A::id('payment'))->assertOk()->getContent();

        $head = InPlace::part($html, 'paymentHead');
        $this->assertStringContainsString('<h1 class="page-title">Payment P-PAYMEN</h1>', $head);
        $this->assertStringContainsString('$50.00 from Sample Payer, received 15 Jan 2030.', $head);
        $this->assertStringNotContainsString('data-testid="save"', $head, 'A payment has no field, so no Save.');
        $this->assertMatchesRegularExpression('#<a class="dropdown-item" href="http://localhost/admin/payments/'.A::id('payment').'/refund" data-mh-modal(="")? data-mh-target="paymentHead paymentActs paymentFacts paymentGlance paymentGlanceSummary" data-testid="refund">Refund</a>#', $head);
        $this->assertStringContainsString('data-testid="recordOutsideRefund">Record a refund made outside</a>', $head);
        $this->assertStringContainsString('href="#paymentSummary"', $head);
        $this->assertStringContainsString('href="#paymentRefunds"', $head);
        $this->assertStringNotContainsString('<x-page-header', $html);
    }

    public function test_the_at_a_glance_column_leads_with_the_amount_and_says_what_became_of_the_money_each_line_a_link_to_its_tab(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', [
            'method' => 'cash', 'refunded' => M::money(1000), 'refundable' => M::money(4000), 'companyReference' => 'ch_sample', 'openRefundOrders' => [],
            'paidLines' => [M::paidLine('invoice', 'line', 3000), M::paidLine('invoice', 'second', 1000), M::paidLine('other', 'line', 1000)],
            'dispute' => ['id' => A::id('dispute'), 'etag' => '"r9e40d60514dc440c7a533579f2bf105c"', 'state' => 'won'],
        ]));
        $this->api->answer('GET', '/api/v1/payments/'.A::id('plain'), 200, M::payment('plain'));

        $html = (string) $this->get('/admin/payments/'.A::id('payment'))->assertOk()->getContent();
        $plain = (string) $this->get('/admin/payments/'.A::id('plain'))->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="recordAsideLead"', $html, 'Both cards stand in the lead, above the tabs on a phone.');
        $this->assertMatchesRegularExpression('#data-testid="glanceStatus">Disputed</span>.*data-testid="glanceFigure">\$50.00</p>.*data-testid="glanceUnder">Cash · 15 Jan 2030 · <a href="[^"]+" data-testid="payer">Sample Payer</a></p>#s', InPlace::part($html, 'paymentGlance'));
        $summary = InPlace::part($html, 'paymentGlanceSummary');
        preg_match_all('#<dt>([^<]+)</dt>#', $summary, $terms);
        $this->assertSame(['Applied to', 'Refunded', 'Refundable', 'Left as credit', 'Refunds waiting', 'Dispute', 'Reference'], $terms[1]);
        $this->assertStringContainsString('data-testid="glanceApplied"><a href="#paymentSummary">2 invoices</a>', $summary, 'An invoice is counted once, whatever lines of it were paid.');
        foreach (['glanceRefunded' => '$10.00', 'glanceRefundable' => '$40.00', 'glanceRefundsWaiting' => 'None'] as $testid => $words) {
            $this->assertStringContainsString('data-testid="'.$testid.'"><a href="#paymentRefunds">'.$words.'</a>', $summary, $testid.' links to the Refunds tab.');
        }
        $this->assertStringContainsString('data-testid="glanceCredit"><a href="#paymentSummary">None</a>', $summary);
        $this->assertStringContainsString('data-testid="glanceReference">ch_sample</dd>', $summary);
        $this->assertStringContainsString('data-testid="glanceStatus">Received</span>', InPlace::part($plain, 'paymentGlance'));
        preg_match_all('#<dt>([^<]+)</dt>#', InPlace::part($plain, 'paymentGlanceSummary'), $plainTerms);
        $this->assertSame(['Applied to', 'Refunded', 'Refundable', 'Left as credit', 'Dispute'], $plainTerms[1], 'Refunds waiting and Reference are left out where the read does not give them.');
    }

    public function test_keep_it_as_credit_stands_in_more_with_its_key_and_tag_and_opens_again_refused(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment', ['awaitingDecision' => true, 'leftAsCredit' => M::money(2000)]));
        $this->api->answer('POST', '/api/v1/payments/'.A::id('payment').'/releaseCredit', 409, A::refusal('refundUnderWay', 'A refund of this payment is under way.'));
        $page = '/admin/payments/'.A::id('payment');

        $head = InPlace::part((string) $this->get($page)->getContent(), 'paymentHead');
        $this->assertStringContainsString('data-testid="paymentStatus">Waiting for a decision</span>', $head);
        $this->assertMatchesRegularExpression('#<details class="mh-confirm-action" id="releaseCredit" data-mh-confirm-action(="")? data-testid="releaseForm">#', $head, 'Closed until the press is refused.');
        $this->assertMatchesRegularExpression('#name="idempotencyKey" value="[0-9a-f]{32}"#', $head);
        $this->assertStringContainsString('data-mh-target="paymentActs paymentHead paymentFacts paymentGlance paymentGlanceSummary"', $head);
        $this->assertStringNotContainsString('data-testid="recordOutsideRefund"', $head, 'A payment waiting for the decision offers its two ways out alone.');

        $this->from($page)->post($page.'/creditRelease', ['etag' => '"rTestTag"', 'reason' => 'Keep it.', 'idempotencyKey' => str_repeat('a', 32)])->assertRedirect('http://localhost'.$page);
        $refused = InPlace::part((string) $this->get($page)->getContent(), 'paymentHead');

        $this->assertStringContainsString('A refund of this payment is under way.', $refused, 'The refusal stands in the box, in the head the press redraws.');
        $this->assertStringContainsString('data-mh-confirm-action-opens', $refused);
    }

    public function test_a_page_opened_from_another_page_carries_that_pages_address_and_goes_back_there(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));
        $page = '/admin/payments/'.A::id('payment');
        $account = '/admin/people/'.A::id('payer').'/account?cursor=next';

        $this->withHeader('referer', 'http://localhost'.$account)->get($page)
            ->assertStatus(303)->assertRedirect('http://localhost'.$page.'?'.ListAddress::FIELD.'='.rawurlencode($account));
        $this->withHeader('referer', 'http://localhost'.$page.'/refund')->get($page)->assertOk();
        $this->withHeader('referer', 'https://elsewhere.example/admin/invoices')->get($page)->assertOk();
        $html = (string) $this->withHeader('referer', 'http://localhost'.$page)->get($page.'?'.ListAddress::FIELD.'='.rawurlencode($account))->assertOk()->getContent();

        $head = InPlace::part($html, 'paymentHead');
        $this->assertStringContainsString('href="'.e($account).'" title="Back to '.OpenedFrom::ELSEWHERE.'" data-testid="back"', $head);
        $this->assertStringNotContainsString('rel="next"', $head);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/payments/'.A::id('payment').'/neighbors'), 'An address that is no list of payments asks no neighbors.');
    }

    public function test_a_refund_order_steps_among_the_stuck_refunds_goes_back_to_the_queue_or_to_its_payment(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/refundOrders/'.A::id('order'), 200, M::refundOrder('order', ['state' => 'pending', 'stuck' => true, 'confirmedAt' => A::MOMENT]));
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));
        $this->api->answer('GET', '/api/v1/refundOrders/'.A::id('order').'/neighbors', 200, self::neighbors('Sample Payer, $10.00', 'Sample Payer, $20.00'));
        $page = '/admin/refundOrders/'.A::id('order');
        $kept = ListAddress::FIELD.'='.rawurlencode('/admin/refundOrders/stuck');

        $listed = InPlace::part((string) $this->get($page.'?'.$kept)->assertOk()->getContent(), 'refundHead');
        $queued = InPlace::part((string) $this->get($page.'?from=queue')->assertOk()->getContent(), 'refundHead');
        $direct = (string) $this->get($page)->assertOk()->getContent();

        $this->assertSame([['stuck' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/refundOrders/'.A::id('order').'/neighbors'), 'query'));
        $this->assertStringContainsString('href="'.url('/admin/refundOrders/'.A::id('after')).'?'.$kept.'" rel="next"', $listed);
        $this->assertStringContainsString('data-testid="place">2 of 3</span>', $listed);
        $this->assertStringContainsString('href="http://localhost/admin/queues/paymentsWithNoMember" title="Back to '.QueueWords::title(QueueKey::PaymentsWithNoMember, 2).'" data-testid="back"', $queued);
        $this->assertStringContainsString('href="http://localhost/admin/payments/'.A::id('payment').'" title="Back to Payment P-PAYMEN" data-testid="back"', InPlace::part($direct, 'refundHead'));
        $this->assertStringContainsString('data-testid="paymentLink">Payment P-PAYMEN</a>', $direct, 'The payment the old head led back to stands in the summary.');
        $this->assertStringContainsString('href="http://localhost/admin/refundOrders/'.A::id('order').'?from=queue" data-mh-target="refundHead refundActs refundFacts">Check again</a>', (string) $this->get($page.'?from=queue')->getContent());
        $this->assertStringContainsString('data-testid="settleRefund">Settle manually</a>', $listed);
        $this->assertStringNotContainsString('data-testid="save"', $listed);
        $this->assertStringNotContainsString('data-testid="sectionLinks"', $listed, 'One section draws no links.');
    }

    public function test_confirm_the_refund_stands_in_more_with_its_key_and_tag(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/refundOrders/'.A::id('order'), 200, M::refundOrder('order'));
        $this->api->answer('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));

        $head = InPlace::part((string) $this->get('/admin/refundOrders/'.A::id('order'))->getContent(), 'refundHead');

        $this->assertStringContainsString('action="http://localhost/admin/refundOrders/'.A::id('order').'/confirmation"', $head);
        $this->assertStringContainsString('data-mh-target="refundActs refundHead refundFacts"', $head);
        $this->assertMatchesRegularExpression('#name="idempotencyKey" value="[0-9a-f]{32}"#', $head);
        $this->assertStringContainsString('name="etag" value="&quot;', $head);
    }

    public function test_confirm_the_refund_and_settle_manually_are_drawn_disabled_without_the_permission(): void
    {
        $this->signInHolding(['money.refundOrder.view', 'money.payment.view', 'money.charge.view']);
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));
        $this->api->answer('GET', '/api/v1/refundOrders/'.A::id('order'), 200, M::refundOrder('order'));
        $this->api->answer('GET', '/api/v1/refundOrders/'.A::id('order'), 200, M::refundOrder('order', ['state' => 'pending', 'stuck' => true, 'confirmedAt' => A::MOMENT]));

        self::assertControlDisabled($this->get('/admin/refundOrders/'.A::id('order')), 'confirmRefund');
        self::assertControlDisabled($this->get('/admin/refundOrders/'.A::id('order')), 'settleRefund');
    }

    public function test_a_charge_steps_among_the_stuck_charges_and_opened_directly_goes_back_to_payments(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/charges/'.A::id('charge'), 200, M::charge('charge', ['state' => 'pending', 'stuck' => true, 'settledAt' => null, 'paymentId' => null]));
        $this->api->answer('GET', '/api/v1/charges/'.A::id('charge').'/neighbors', 200, self::neighbors('Sample Payer, $10.00', 'Sample Payer, $20.00'));
        $kept = ListAddress::FIELD.'='.rawurlencode('/admin/charges/stuck');

        $listed = InPlace::part((string) $this->get('/admin/charges/'.A::id('charge').'?'.$kept)->assertOk()->getContent(), 'chargeHead');
        $direct = InPlace::part((string) $this->get('/admin/charges/'.A::id('charge'))->assertOk()->getContent(), 'chargeHead');

        $this->assertSame([['stuck' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/charges/'.A::id('charge').'/neighbors'), 'query'));
        $this->assertStringContainsString('href="'.url('/admin/charges/'.A::id('before')).'?'.$kept.'" rel="prev"', $listed);
        $this->assertStringContainsString('data-testid="settleCharge">Settle manually</a>', $listed);
        $this->assertStringNotContainsString('data-testid="save"', $listed);
        $this->assertStringContainsString('href="http://localhost/admin/payments" title="Back to Payments" data-testid="back"', $direct);
    }

    public function test_each_press_comes_back_to_the_page_as_it_was_opened(): void
    {
        $this->signInHolding(self::TREASURER);
        $payment = '/admin/payments/'.A::id('payment');
        $order = '/admin/refundOrders/'.A::id('order');
        $charge = '/admin/charges/'.A::id('charge');
        $fromList = static fn (string $list): string => '?'.ListAddress::FIELD.'='.rawurlencode($list);
        $this->api->answer('POST', '/api/v1/payments/'.A::id('payment').'/releaseCredit', 200, M::payment('payment'));
        $this->api->answer('PUT', '/api/v1/payments/'.A::id('payment').'/companyReference', 422, A::refusal('chargeNotMatched', 'That charge is for $45.00.'));
        $this->api->answer('POST', '/api/v1/refundOrders/'.A::id('order').'/confirm', 202, M::refundOrder('order', ['state' => 'ordered']));
        $this->api->answer('POST', '/api/v1/refundOrders/'.A::id('order').'/settle', 200, M::refundOrder('order', ['state' => 'succeeded']));
        $this->api->answer('POST', '/api/v1/charges/'.A::id('charge').'/settle', 200, M::charge('charge'));
        $this->api->answer('POST', '/api/v1/payments/'.A::id('payment').'/refunds', 201, M::refund('refund', 5000));

        $this->post($payment.'/creditRelease'.$fromList('/admin/payments'), ['etag' => '"rTestTag"', 'reason' => 'Keep it.', 'idempotencyKey' => str_repeat('a', 32)])
            ->assertRedirect('http://localhost'.$payment.$fromList('/admin/payments'));
        $this->post($payment.'/companyReference'.$fromList('/admin/people'), ['etag' => '"rTestTag"', 'companyReference' => 'ch_other'])
            ->assertRedirect('http://localhost'.$payment.$fromList('/admin/people'));
        $this->post($payment.'/outsideRefunds'.$fromList('/admin/payments'), ['amount' => '50.00', 'givenBackOn' => '2030-01-14', 'reason' => 'Cash.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('h', 32)])
            ->assertRedirect('http://localhost'.$payment.$fromList('/admin/payments'));
        $this->post($order.'/confirmation'.$fromList('/admin/refundOrders/stuck'), ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('f', 32)])
            ->assertRedirect('http://localhost'.$order.$fromList('/admin/refundOrders/stuck'));
        $this->post($order.'/handSettlement'.$fromList('/admin/refundOrders/stuck'), ['etag' => '"rTestTag"', 'outcome' => 'notGivenBack', 'idempotencyKey' => str_repeat('g', 32)])
            ->assertRedirect('http://localhost'.$order.$fromList('/admin/refundOrders/stuck'));
        $this->post($charge.'/handSettlement'.$fromList('/admin/charges/stuck'), ['etag' => '"rTestTag"', 'outcome' => 'notTaken', 'idempotencyKey' => str_repeat('i', 32)])
            ->assertRedirect('http://localhost'.$charge.$fromList('/admin/charges/stuck'));

        $this->assertSame(str_repeat('a', 32), $this->api->callsTo('POST', '/api/v1/payments/'.A::id('payment').'/releaseCredit')[0]['headers']['Idempotency-Key']);
        $this->assertSame(str_repeat('f', 32), $this->api->callsTo('POST', '/api/v1/refundOrders/'.A::id('order').'/confirm')[0]['headers']['Idempotency-Key']);
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/refundOrders/'.A::id('order').'/settle'));
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/charges/'.A::id('charge').'/settle'));
    }

    public function test_charging_the_saved_card_leads_to_the_charge_with_the_invoice_as_its_way_back_and_its_sentence(): void
    {
        $this->signInHolding([...self::TREASURER, 'money.invoice.pay']);
        $invoice = '/admin/invoices/'.A::id('invoice').'?cursor=here';
        $this->api->answer('POST', '/api/v1/invoices/'.A::id('invoice').'/pay', 202, ['charge' => M::charge('charge', ['state' => 'ordered', 'settledAt' => null, 'paymentId' => null]), 'creditApplied' => M::money(0)]);
        $this->api->answer('GET', '/api/v1/charges/'.A::id('charge'), 200, M::charge('charge', ['state' => 'ordered', 'settledAt' => null, 'paymentId' => null]));

        $pressed = $this->from('http://localhost'.$invoice)->post('/admin/invoices/'.A::id('invoice').'/charge', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('b', 32), ChargeInvoice::SHOWN => '1800 USD']);
        $pressed->assertRedirect('http://localhost/admin/charges/'.A::id('charge').'?'.ListAddress::FIELD.'='.rawurlencode($invoice));
        $html = (string) $this->get((string) $pressed->headers->get('Location'))->assertOk()->getContent();

        $this->assertStringContainsString('The saved card is being charged. This page says when the payment company has answered.', $html, 'No redirect stands between the press and its page, so its sentence is drawn.');
        $this->assertStringContainsString('href="'.e($invoice).'" title="Back to '.OpenedFrom::ELSEWHERE.'" data-testid="back"', InPlace::part($html, 'chargeHead'));
    }

    public function test_ordering_a_refund_leads_to_the_order_with_the_payment_as_its_way_back_and_its_sentence(): void
    {
        $this->signInHolding(self::TREASURER);
        $payment = '/admin/payments/'.A::id('payment').'?'.ListAddress::FIELD.'='.rawurlencode('/admin/payments');
        $this->api->answer('POST', '/api/v1/payments/'.A::id('payment').'/refundOrders', 201, M::refundOrder('order'));
        $this->api->answer('GET', '/api/v1/refundOrders/'.A::id('order'), 200, M::refundOrder('order'));
        $this->api->answer('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));

        $pressed = $this->from('http://localhost'.$payment)->post('/admin/payments/'.A::id('payment').'/refundOrders', ['amount' => '50', 'reason' => 'Moved away.', 'currency' => 'USD', 'lines' => [A::id('line') => '50.00'], 'idempotencyKey' => str_repeat('c', 32)]);
        $pressed->assertRedirect('http://localhost/admin/refundOrders/'.A::id('order').'?'.ListAddress::FIELD.'='.rawurlencode($payment));
        $html = (string) $this->get((string) $pressed->headers->get('Location'))->assertOk()->getContent();

        $this->assertStringContainsString('The refund is ordered. Nothing is refunded until you confirm it in More.', $html);
        $this->assertStringContainsString('href="'.e($payment).'" title="Back to Payment P-PAYMEN" data-testid="back"', InPlace::part($html, 'refundHead'), 'Back leads to the payment as it was opened, its own stepping kept.');
    }

    public function test_the_refund_form_drawn_as_a_page_is_never_the_way_back(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('POST', '/api/v1/payments/'.A::id('payment').'/refundOrders', 201, M::refundOrder('order'));

        $this->from('http://localhost/admin/payments/'.A::id('payment').'/refund')->post('/admin/payments/'.A::id('payment').'/refundOrders', ['amount' => '50', 'reason' => 'Moved away.', 'currency' => 'USD', 'lines' => [A::id('line') => '50.00'], 'idempotencyKey' => str_repeat('c', 32)])
            ->assertRedirect('http://localhost/admin/refundOrders/'.A::id('order').'?'.ListAddress::FIELD.'='.rawurlencode('/admin/payments/'.A::id('payment')));
    }

    public function test_a_page_opened_by_a_link_keeps_what_the_last_press_flashed_across_its_one_redirect(): void
    {
        $this->signInHolding(self::TREASURER);
        $order = '/admin/refundOrders/'.A::id('order');
        $this->api->answer('POST', '/api/v1/refundOrders/'.A::id('order').'/confirm', 409, A::refusal('paymentDisputed', 'This payment is disputed with the payer\'s bank, so it is not refunded here.'));
        $this->api->fallback('GET', '/api/v1/refundOrders/'.A::id('order'), 200, M::refundOrder('order'));
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));

        $this->post($order.'/confirmation', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('f', 32)])->assertRedirect('http://localhost'.$order);
        $moved = $this->withHeader('referer', 'http://localhost/admin/payments/'.A::id('payment'))->get($order)->assertStatus(303);
        $html = (string) $this->get((string) $moved->headers->get('Location'))->assertOk()->getContent();

        $this->assertStringContainsString('This payment is disputed with the payer\'s bank, so it is not refunded here.', InPlace::part($html, 'refundHead'), 'The refusal stands in Confirm\'s box, opened again.');
        $this->assertStringContainsString('data-mh-confirm-action-opens', InPlace::part($html, 'refundHead'));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function crafted(): iterable
    {
        yield 'another site' => ['https://elsewhere.example/admin/people'];
        yield 'a host with no scheme' => ['//elsewhere.example/admin/people'];
        yield 'a backslash' => ['/\\elsewhere.example/admin/people'];
        yield 'a scheme of script' => ['javascript:alert(1)'];
        yield 'a page that is no admin page' => ['/portal/teaching/practice/tour'];
        yield 'a GET that sets state' => ['/confirm/cancel?token=x'];
        yield 'too long' => ['/admin/people?q='.str_repeat('a', 1000)];
    }

    #[DataProvider('crafted')]
    public function test_a_crafted_way_back_is_never_drawn_and_no_redirect_leaves_the_admin_screens(string $from): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/payments/'.A::id('payment'), 200, M::payment('payment'));
        $this->api->fallback('GET', '/api/v1/refundOrders/'.A::id('order'), 200, M::refundOrder('order'));
        $this->api->fallback('GET', '/api/v1/charges/'.A::id('charge'), 200, M::charge('charge'));
        $field = '?'.ListAddress::FIELD.'='.rawurlencode($from);

        foreach ([['/admin/payments/'.A::id('payment'), 'paymentHead', 'http://localhost/admin/payments'], ['/admin/refundOrders/'.A::id('order'), 'refundHead', 'http://localhost/admin/payments/'.A::id('payment')], ['/admin/charges/'.A::id('charge'), 'chargeHead', 'http://localhost/admin/payments']] as [$page, $head, $back]) {
            $html = (string) $this->get($page.$field)->assertOk()->getContent();
            $this->assertStringContainsString('href="'.$back.'" title="Back to ', InPlace::part($html, $head), "{$page}: Back is the page's own.");
            $this->withHeader('referer', str_starts_with($from, '/') && ! str_starts_with($from, '//') ? 'http://localhost'.$from : $from)->get($page)->assertOk();
        }
        $this->withHeader('referer', 'http://localhost//elsewhere.example/admin/people')->get('/admin/payments/'.A::id('payment'))->assertOk();
    }

    /**
     * A list's answer of a record's neighbors: the record second of three.
     *
     * @param  string  $before  The name of the record before.
     * @param  string  $after  The name of the record after.
     * @return array<string, mixed>
     */
    private static function neighbors(string $before, string $after): array
    {
        return [
            'etag' => '"rf3bc321ade091197facebffa883f5a44"',
            'previous' => ['id' => A::id('before'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => $before],
            'next' => ['id' => A::id('after'), 'etag' => '"r55537de59c290faa783cfdfc26f2205b"', 'name' => $after],
            'place' => 2, 'totalSize' => 3, 'totalSizeIsMore' => false, 'inList' => true,
        ];
    }
}
