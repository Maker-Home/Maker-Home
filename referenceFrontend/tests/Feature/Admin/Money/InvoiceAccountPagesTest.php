<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\Http\Controllers\Admin\Money\Accounts\OrderPayout;
use App\Http\Controllers\Admin\Money\Accounts\ShowPayoutOrder;
use App\Http\Controllers\Admin\Money\Invoices\ChargeInvoice;
use App\Http\Controllers\Admin\Money\Invoices\ShowInvoice;
use App\Services\Admin\AdminFeedback;
use App\Services\SignIn\SessionSignInStore;
use App\Support\Admin\Lists\ListAddress;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Kit\NoPermission;
use App\Support\SignIn\TokenGrant;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\InPlace;

/**
 * An invoice's, a person's account's and an order to pay credit out's pages under the record head
 * (docs/design.md ADM-1, PAY-5, PAY-16, PAY-19, PAY-41): none draws Save; an invoice's and an account's one
 * main act stands where Save would and More holds the rest, each with the key, the tag and the parts it sent
 * before; an account draws Back alone to the person, by name; an order steps through the person's orders,
 * opened from their account, its neighbors read with the person's id and the order's, and Back alone leads
 * to the account otherwise. Each press comes back to the page as it was opened, a press that leads to one of
 * these pages names its way back, and a press the person may not make is refused before anything is sent.
 */
final class InvoiceAccountPagesTest extends AdminScreenTestCase
{
    /** A treasurer: every permission these pages and their presses ask. */
    private const array TREASURER = ['money.invoice.view', 'money.invoice.create', 'money.invoiceAdjustment.create', 'money.invoice.pay', 'money.payment.create', 'money.payment.view', 'money.charge.view', 'money.account.view', 'money.creditPayoutOrder.create', 'money.creditPayoutOrder.confirm', 'money.creditPayoutOrder.view', 'members.person.view'];

    /** A person who may read each page and press nothing on it. */
    private const array READER = ['money.invoice.view', 'money.payment.view', 'money.account.view', 'money.creditPayoutOrder.view', 'members.person.view'];

    public function test_an_invoice_stands_under_the_head_with_record_a_payment_where_save_would_and_the_charge_in_more(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));

        $html = (string) $this->get('/admin/invoices/'.A::id('invoice'))->assertOk()->getContent();

        $head = InPlace::part($html, 'invoiceHead');
        $this->assertStringContainsString('<h1 class="page-title">Invoice I-INVOIC</h1>', $head);
        $this->assertStringContainsString('data-testid="invoiceState"', $head);
        $this->assertStringNotContainsString('data-testid="save"', $head, 'An invoice has no field, so no Save.');
        $this->assertMatchesRegularExpression('#data-testid="more".*data-testid="chargeForm".*</details>.*data-mh-invoice-print="" hidden="" data-testid="invoicePrint">Print</button>.*data-testid="recordPayment"#s', $head, 'The charge stands in More, then Print, drawn hidden for its script, and Record a payment last, where Save would.');
        $this->assertStringContainsString('action="http://localhost/admin/invoices/'.A::id('invoice').'/charge"', $head);
        $this->assertStringContainsString('data-mh-target="'.ShowInvoice::CHARGE.'"', $head);
        $this->assertMatchesRegularExpression('#name="idempotencyKey" value="[0-9a-f]{32}"#', $head);
        $this->assertStringContainsString('name="etag" value="&quot;', $head);
        $this->assertStringContainsString('data-mh-target="'.ShowInvoice::HEAD.'" data-testid="recordPayment"', $head);
        $this->assertStringNotContainsString('data-testid="sectionLinks"', $head, 'One section, the invoice document, so no tabs.');
        $this->assertStringContainsString('href="http://localhost/admin/invoices" title="Back to Invoices" data-testid="back"', $head);
        $this->assertStringContainsString('data-testid="adjustLine"', InPlace::part($html, 'invoiceFacts'), 'Adjust stays on its line.');
    }

    public function test_an_invoice_paid_offers_no_act_and_a_refused_charge_stands_as_a_notice(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('POST', '/api/v1/invoices/'.A::id('invoice').'/pay', 409, A::refusal('nothingOwed', 'This invoice is paid in full.'));
        $this->api->fallback('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice', ['state' => 'paid', 'paid' => M::money(1500), 'owed' => M::money(0)]));

        $this->from('http://localhost/admin/invoices/'.A::id('invoice'))->post('/admin/invoices/'.A::id('invoice').'/charge', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('a', 32), ChargeInvoice::SHOWN => '1800 USD']);
        $html = (string) $this->get('/admin/invoices/'.A::id('invoice'))->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="more"', InPlace::part($html, 'invoiceHead'));
        $this->assertStringNotContainsString('data-testid="recordPayment"', InPlace::part($html, 'invoiceHead'));
        $this->assertStringContainsString('This invoice is paid in full.', InPlace::part($html, 'invoiceActs'), 'The refusal is brought before the person where its box is gone.');
    }

    public function test_each_press_of_an_invoice_comes_back_to_the_page_as_it_was_opened(): void
    {
        $this->signInHolding(self::TREASURER);
        $page = '/admin/invoices/'.A::id('invoice');
        $kept = '?'.ListAddress::FIELD.'='.rawurlencode('/admin/invoices?state=open');
        $opened = $page.$kept;
        $this->api->respond('POST', '/api/v1/invoices/'.A::id('invoice').'/pay', 202, ['charge' => null, 'creditApplied' => M::money(1500)]);
        $this->api->respond('POST', '/api/v1/invoices/'.A::id('invoice').'/payments', 201, M::payment('recorded', ['method' => 'check']));
        $this->api->respond('POST', '/api/v1/invoices/'.A::id('invoice').'/adjustments', 201, M::adjustment('adjustment', 'invoice', 'line', 'waive', 500));

        $this->api->fallback('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice').'/neighbors', 403, A::refusal('permissionMissing', 'You may not list invoices.'));
        $adjust = $page.'/lines/'.A::id('line').'/adjust'.$kept;
        $this->assertStringContainsString('href="http://localhost'.e($adjust).'"', (string) $this->get($opened)->assertOk()->getContent(), 'Adjust opens its dialog carrying where the page was opened from.');
        $this->assertStringContainsString('action="http://localhost'.$page.'/lines/'.A::id('line').'/adjustments'.e($kept).'"', (string) $this->get($adjust)->assertOk()->getContent(), 'The dialog\'s form passes it on.');

        $this->post($page.'/charge'.$kept, ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('b', 32), ChargeInvoice::SHOWN => '0 USD'])->assertRedirect('http://localhost'.$opened);
        $this->post($page.'/outsidePayments'.$kept, ['method' => 'check', 'amount' => '15.00', 'receivedOn' => '2030-01-14', 'currency' => 'USD', 'idempotencyKey' => str_repeat('c', 32)])->assertRedirect('http://localhost'.$opened);
        $this->post($page.'/lines/'.A::id('line').'/adjustments'.$kept, ['type' => 'waive', 'amount' => '5', 'reason' => 'Forgiven.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('d', 32)])->assertRedirect('http://localhost'.$opened);

        $this->assertSame(str_repeat('b', 32), $this->api->callsTo('POST', '/api/v1/invoices/'.A::id('invoice').'/pay')[0]['headers']['Idempotency-Key']);
        $this->assertSame(str_repeat('c', 32), $this->api->callsTo('POST', '/api/v1/invoices/'.A::id('invoice').'/payments')[0]['headers']['Idempotency-Key']);
        $this->assertSame(str_repeat('d', 32), $this->api->callsTo('POST', '/api/v1/invoices/'.A::id('invoice').'/adjustments')[0]['headers']['Idempotency-Key']);
    }

    public function test_a_press_the_person_may_not_make_is_refused_before_anything_is_sent(): void
    {
        $this->signInHolding(self::READER);
        $this->api->fallback('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));
        $page = '/admin/invoices/'.A::id('invoice');
        $order = '/admin/creditPayouts/'.A::id('order');

        $this->from('http://localhost'.$page)->post($page.'/charge', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('a', 32), ChargeInvoice::SHOWN => '1800 USD'])->assertRedirect('http://localhost'.$page);
        $this->assertSame(['form' => ShowInvoice::CHARGE_FORM, 'code' => 'permissionMissing', 'message' => NoPermission::WORDS, 'fields' => []], session(AdminFeedback::REFUSAL));
        $this->post($page.'/outsidePayments', ['method' => 'check', 'amount' => '15.00', 'receivedOn' => '2030-01-14', 'currency' => 'USD', 'idempotencyKey' => str_repeat('b', 32)])->assertRedirect('http://localhost'.$page.'/payment');
        $this->post($page.'/lines/'.A::id('line').'/adjustments', ['type' => 'void', 'amount' => '5', 'reason' => 'Twice.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('c', 32)])->assertRedirect('http://localhost'.$page.'/lines/'.A::id('line').'/adjust');
        $this->post('/admin/people/'.A::id('payer').'/invoices', ['lines' => [['type' => 'fee', 'words' => 'A blade', 'amount' => '10']], 'reason' => 'Broken.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('d', 32)])->assertRedirect('http://localhost/admin/people/'.A::id('payer').'/invoices/new');
        $this->post('/admin/people/'.A::id('payer').'/creditPayouts', ['amount' => '20', 'method' => 'check', 'currency' => 'USD', 'idempotencyKey' => str_repeat('e', 32)])->assertRedirect('http://localhost/admin/people/'.A::id('payer').'/creditPayouts/new');
        $this->from('http://localhost'.$order)->post($order.'/confirmation', ['idempotencyKey' => str_repeat('f', 32)])->assertRedirect('http://localhost'.$order);
        $this->assertSame(['form' => ShowPayoutOrder::CONFIRM_FORM, 'code' => 'permissionMissing', 'message' => NoPermission::WORDS, 'fields' => []], session(AdminFeedback::REFUSAL));

        foreach (['/api/v1/invoices/'.A::id('invoice').'/pay', '/api/v1/invoices/'.A::id('invoice').'/payments', '/api/v1/invoices/'.A::id('invoice').'/adjustments', '/api/v1/invoices', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders', '/api/v1/creditPayoutOrders/'.A::id('order').'/confirm'] as $path) {
            $this->assertSame([], $this->api->callsTo('POST', $path), "Nothing is sent to {$path}.");
        }
    }

    public function test_a_press_refused_before_sending_is_drawn_for_the_person_on_its_page(): void
    {
        $this->signInHolding(self::READER);
        $this->api->fallback('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));
        $this->api->fallback('GET', '/api/v1/creditPayoutOrders/'.A::id('order'), 200, M::payoutOrder('order'));
        $page = '/admin/invoices/'.A::id('invoice');
        $order = '/admin/creditPayouts/'.A::id('order');

        $this->from('http://localhost'.$page)->post($page.'/charge', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('a', 32), ChargeInvoice::SHOWN => '1800 USD']);
        $invoice = (string) $this->get($page)->getContent();
        $this->from('http://localhost'.$order)->post($order.'/confirmation', ['idempotencyKey' => str_repeat('b', 32)]);
        $payout = (string) $this->get($order)->getContent();
        $this->post($page.'/outsidePayments', ['method' => 'check', 'amount' => '15.00', 'receivedOn' => '2030-01-14', 'currency' => 'USD', 'idempotencyKey' => str_repeat('c', 32)]);
        $recordForm = (string) $this->get($page.'/payment')->getContent();
        $this->post($page.'/lines/'.A::id('line').'/adjustments', ['type' => 'void', 'amount' => '5', 'reason' => 'Twice.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('d', 32)]);
        $adjustForm = (string) $this->get($page.'/lines/'.A::id('line').'/adjust')->getContent();

        $this->assertStringContainsString(NoPermission::WORDS, InPlace::part($invoice, 'invoiceActs'), 'The charge\'s box is not drawn for them, so its refusal stands as a notice.');
        $this->assertStringContainsString(NoPermission::WORDS, InPlace::part($payout, 'payoutActs'), 'And the confirmation\'s.');
        $this->assertStringContainsString(NoPermission::WORDS, $recordForm, 'A modal\'s refusal stands in its form.');
        $this->assertStringContainsString(NoPermission::WORDS, $adjustForm);
    }

    public function test_where_the_token_cannot_be_read_the_press_is_sent_for_the_server_to_answer(): void
    {
        $this->withSession([SessionSignInStore::GRANT => (new TokenGrant('access', 'refresh', time() + 600))->toArray()]);
        $this->api->fallback('GET', '/api/v1/tokens/current', 503, A::refusal('unavailable', 'Try again in a moment.'));
        $this->api->respond('POST', '/api/v1/creditPayoutOrders/'.A::id('order').'/confirm', 201, M::payoutOrder('order', ['state' => 'confirmed', 'confirmedAt' => A::MOMENT]));
        $this->api->respond('POST', '/api/v1/invoices/'.A::id('invoice').'/pay', 202, ['charge' => null, 'creditApplied' => M::money(1500)]);

        $this->post('/admin/creditPayouts/'.A::id('order').'/confirmation', ['idempotencyKey' => str_repeat('a', 32)]);
        $this->post('/admin/invoices/'.A::id('invoice').'/charge', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('b', 32), ChargeInvoice::SHOWN => '0 USD']);

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/creditPayoutOrders/'.A::id('order').'/confirm'), 'Nothing is known of the person\'s permissions, so the server decides.');
        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/invoices/'.A::id('invoice').'/pay'));
    }

    public function test_the_payers_own_invoice_may_be_charged_by_a_person_who_holds_no_permission_to_charge_every_invoice(): void
    {
        $this->personId = A::id('payer');
        $this->signInHolding(self::READER);
        $path = '/api/v1/invoices/'.A::id('invoice').'/pay';
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));
        $this->api->respond('POST', $path, 202, ['charge' => null, 'creditApplied' => M::money(1500)]);

        $this->post('/admin/invoices/'.A::id('invoice').'/charge', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('a', 32), ChargeInvoice::SHOWN => '0 USD']);

        $this->assertCount(1, $this->api->callsTo('POST', $path), 'Their own invoice is charged, as the page offers it.');
    }

    public function test_an_account_stands_under_the_head_with_back_to_the_person_pay_out_where_save_would_and_create_in_more(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->scriptAccount([M::payoutOrder('order')]);

        $html = (string) $this->get('/admin/people/'.A::id('payer').'/account?cursor=here')->assertOk()->getContent();

        $head = InPlace::part($html, 'accountHead');
        $this->assertStringContainsString('<h1 class="page-title">Sample Payer\'s account</h1>', $head);
        $this->assertStringContainsString('href="http://localhost/admin/people/'.A::id('payer').'" title="Back to Sample Payer" data-testid="back"', $head);
        $this->assertStringNotContainsString('data-testid="previous"', $head, 'No list holds accounts.');
        $this->assertStringNotContainsString('data-testid="save"', $head);
        $this->assertMatchesRegularExpression('#data-testid="more".*data-testid="raiseInvoice">Create an invoice</a>.*data-testid="payOut"#s', $head);
        $this->assertStringContainsString('href="#accountOverview"', $head);
        $this->assertStringContainsString('href="#accountPayouts"', $head);
        $this->assertStringContainsString('href="'.url('/admin/creditPayouts/'.A::id('order')).'?'.ListAddress::FIELD.'='.rawurlencode('/admin/people/'.A::id('payer').'/account?cursor=here').'"', InPlace::part($html, 'payoutsList'), 'Each order carries the account\'s address, its page of orders kept.');
    }

    public function test_an_accounts_acts_are_drawn_disabled_without_the_permission(): void
    {
        $this->signInHolding(self::READER);
        $this->scriptAccount([]);

        $page = $this->get('/admin/people/'.A::id('payer').'/account');

        self::assertControlDisabled($page, 'raiseInvoice');
        self::assertControlDisabled($page, 'payOut');
    }

    public function test_an_order_opened_from_the_account_steps_through_the_persons_orders(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/creditPayoutOrders/'.A::id('order'), 200, M::payoutOrder('order'));
        $this->api->respond('GET', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders/'.A::id('order').'/neighbors', 200, self::neighbors('$10.00', '$30.00'));
        $account = '/admin/people/'.A::id('payer').'/account';
        $kept = ListAddress::FIELD.'='.rawurlencode($account);

        $listed = InPlace::part((string) $this->get('/admin/creditPayouts/'.A::id('order').'?'.$kept)->assertOk()->getContent(), 'payoutHead');
        $direct = InPlace::part((string) $this->get('/admin/creditPayouts/'.A::id('order'))->assertOk()->getContent(), 'payoutHead');

        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders/'.A::id('order').'/neighbors'), 'Read once, and not for the page opened directly.');
        $this->assertStringContainsString('href="'.e($account).'" title="Back to their account" data-testid="back"', $listed, 'Back says where it leads: the account.');
        $this->assertStringContainsString('href="'.url('/admin/creditPayouts/'.A::id('before')).'?'.$kept.'" rel="prev"', $listed);
        $this->assertStringContainsString('Next result: $30.00', $listed);
        $this->assertStringContainsString('data-testid="place">2 of 3</span>', $listed);
        $this->assertStringContainsString('href="http://localhost'.$account.'" title="Back to their account" data-testid="back"', $direct);
        $this->assertStringNotContainsString('data-testid="save"', $direct);
    }

    public function test_an_order_holds_confirm_in_more_with_its_key_and_opens_it_again_refused(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/creditPayoutOrders/'.A::id('order'), 200, M::payoutOrder('order'));
        $this->api->respond('POST', '/api/v1/creditPayoutOrders/'.A::id('order').'/confirm', 422, A::refusal('notEnoughCredit', 'Sample Payer has only $5.00 in credit.'));
        $page = '/admin/creditPayouts/'.A::id('order');

        $head = InPlace::part((string) $this->get($page)->getContent(), 'payoutHead');
        $this->from('http://localhost'.$page)->post($page.'/confirmation', ['idempotencyKey' => str_repeat('a', 32)])->assertRedirect('http://localhost'.$page);
        $refused = (string) $this->get($page)->getContent();

        $this->assertMatchesRegularExpression('#data-testid="more".*action="http://localhost'.preg_quote($page, '#').'/confirmation"#s', $head);
        $this->assertStringContainsString('data-mh-target="'.ShowPayoutOrder::ACTS.'"', $head);
        $this->assertMatchesRegularExpression('#name="idempotencyKey" value="[0-9a-f]{32}"#', $head);
        $this->assertStringNotContainsString('data-mh-confirm-action-opens', $head);
        $box = InPlace::part($refused, 'payoutHead');
        $this->assertStringContainsString('data-mh-confirm-action-opens', $box);
        $this->assertStringContainsString('Sample Payer has only $5.00 in credit.', $box, 'The refusal stands inside its box.');
        $this->assertStringContainsString('then confirm it in More.', InPlace::part($refused, 'payoutActs'));
        $this->assertSame(str_repeat('a', 32), $this->api->callsTo('POST', '/api/v1/creditPayoutOrders/'.A::id('order').'/confirm')[0]['headers']['Idempotency-Key']);
    }

    public function test_confirm_is_drawn_disabled_without_the_permission(): void
    {
        $this->signInHolding(self::READER);
        $this->api->respond('GET', '/api/v1/creditPayoutOrders/'.A::id('order'), 200, M::payoutOrder('order'));

        self::assertControlDisabled($this->get('/admin/creditPayouts/'.A::id('order')), 'confirmPayout');
    }

    public function test_confirming_comes_back_to_the_order_as_it_was_opened(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('POST', '/api/v1/creditPayoutOrders/'.A::id('order').'/confirm', 201, M::payoutOrder('order', ['state' => 'confirmed', 'confirmedAt' => A::MOMENT]));
        $this->api->fallback('GET', '/api/v1/creditPayoutOrders/'.A::id('order'), 200, M::payoutOrder('order'));
        $this->api->fallback('GET', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders/'.A::id('order').'/neighbors', 200, self::neighbors('$10.00', '$30.00'));
        $page = '/admin/creditPayouts/'.A::id('order');
        $kept = '?'.ListAddress::FIELD.'='.rawurlencode('/admin/people/'.A::id('payer').'/account');

        $this->assertStringContainsString('action="http://localhost'.$page.'/confirmation'.e($kept).'"', (string) $this->get($page.$kept)->getContent(), 'The press carries where the page was opened from.');
        $this->post($page.'/confirmation'.$kept, ['idempotencyKey' => str_repeat('b', 32)])->assertRedirect('http://localhost'.$page.$kept);

        $this->assertCount(1, $this->api->callsTo('POST', '/api/v1/creditPayoutOrders/'.A::id('order').'/confirm'));
    }

    public function test_ordering_a_payout_leads_to_the_order_with_the_account_as_its_way_back_and_its_sentence(): void
    {
        $this->signInHolding(self::TREASURER);
        $account = '/admin/people/'.A::id('payer').'/account?cursor=here';
        $this->api->respond('POST', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders', 201, M::payoutOrder('order'));
        $this->api->respond('GET', '/api/v1/creditPayoutOrders/'.A::id('order'), 200, M::payoutOrder('order'));
        $this->api->respond('GET', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders/'.A::id('order').'/neighbors', 200, self::neighbors('$10.00', '$30.00'));

        $to = $this->from('http://localhost'.$account)->post('/admin/people/'.A::id('payer').'/creditPayouts', ['amount' => '20', 'method' => 'check', 'currency' => 'USD', 'idempotencyKey' => str_repeat('c', 32)])
            ->assertRedirect('http://localhost/admin/creditPayouts/'.A::id('order').'?'.ListAddress::FIELD.'='.rawurlencode($account))->headers->get('Location');
        $html = (string) $this->withHeader('Referer', 'http://localhost'.$account)->get((string) $to)->assertOk()->getContent();

        $this->assertStringContainsString(OrderPayout::ORDERED, $html, 'The sentence is drawn on the page the press leads to.');
        $this->assertStringContainsString('data-testid="place">2 of 3</span>', InPlace::part($html, 'payoutHead'), 'It steps through the person\'s orders.');
    }

    public function test_an_order_opened_by_a_link_from_the_account_is_answered_with_its_way_back(): void
    {
        $this->signInHolding(self::TREASURER);
        $account = '/admin/people/'.A::id('payer').'/account';

        $this->withHeader('Referer', 'http://localhost'.$account)->get('/admin/creditPayouts/'.A::id('order'))
            ->assertRedirect('http://localhost/admin/creditPayouts/'.A::id('order').'?'.ListAddress::FIELD.'='.urlencode($account));
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/creditPayoutOrders/'.A::id('order')), 'Nothing is read before the address carries its way back.');
    }

    /**
     * @return array<string, array{string}>
     */
    public static function craftedWaysBack(): array
    {
        return [
            'another site' => ['https://elsewhere.example/admin/people'],
            'a path of another site' => ['//elsewhere.example/admin/people'],
            'a backslash' => ['/\\elsewhere.example'],
            'a script' => ['javascript:alert(1)'],
            'a page outside the admin screens' => ['/portal/profile'],
            'too long' => ['/admin/'.str_repeat('a', 1001)],
            'a climb out of the admin screens' => ['/admin/../portal/profile'],
            'an encoded climb' => ['/admin/%2e%2e/portal/profile'],
            'a climb of a dot' => ['/admin/./../portal/profile'],
        ];
    }

    #[DataProvider('craftedWaysBack')]
    public function test_a_crafted_way_back_leaves_each_page_its_own_back(string $from): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));
        $this->api->fallback('GET', '/api/v1/creditPayoutOrders/'.A::id('order'), 200, M::payoutOrder('order'));
        $query = '?'.ListAddress::FIELD.'='.rawurlencode($from);

        $invoice = InPlace::part((string) $this->get('/admin/invoices/'.A::id('invoice').$query)->assertOk()->getContent(), 'invoiceHead');
        $order = InPlace::part((string) $this->get('/admin/creditPayouts/'.A::id('order').$query)->assertOk()->getContent(), 'payoutHead');

        $this->assertStringContainsString('href="http://localhost/admin/invoices" title="Back to Invoices" data-testid="back"', $invoice);
        $this->assertStringContainsString('href="http://localhost/admin/people/'.A::id('payer').'/account" title="Back to their account" data-testid="back"', $order);
        $this->assertStringNotContainsString(OpenedFrom::ELSEWHERE, $invoice.$order);
    }

    /**
     * Script the reads of the payer's account: the person, the account, and their orders to pay credit out.
     *
     * @param  list<array<string, mixed>>  $orders  The orders listed.
     */
    private function scriptAccount(array $orders): void
    {
        $this->api->respond('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $this->api->respond('GET', '/api/v1/people/'.A::id('payer').'/account', 200, M::account(2000));
        $this->api->fallback('GET', '/api/v1/people/'.A::id('payer').'/creditPayoutOrders', 200, A::list($orders));
    }

    /**
     * A read of a record's neighbors: one before, one after, the second of three.
     *
     * @param  string  $before  The name of the one before.
     * @param  string  $after  The name of the one after.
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
