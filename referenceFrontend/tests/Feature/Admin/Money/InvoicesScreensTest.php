<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\PageCells;

/**
 * The admin's invoices (docs/design.md PAY-5, PAY-12, PAY-19, ADM-1, D268, W-15), with the client faked:
 * the list with the operation's filters, each row carrying the list's address; one invoice with its
 * lines, what paid each and what is owed, every amount drawn as money, stepping through the list it was
 * opened from; raising an invoice by hand and charging it as a step of its own, each refused in the
 * API's words where the role may not; a line adjusted; a payment made outside recorded; and the money
 * group of the menu.
 */
final class InvoicesScreensTest extends AdminScreenTestCase
{
    /** Everything the treasurer does with invoices. */
    private const array TREASURER = ['money.invoice.list', 'money.invoice.view', 'money.invoice.raise', 'money.invoice.adjust', 'money.invoice.pay', 'money.payment.recordOutside', 'money.payment.view', 'money.account.view'];

    public function test_the_list_asks_the_api_its_own_filters_and_each_row_carries_the_lists_address(): void
    {
        $this->signInHolding(self::TREASURER, 'America/New_York');
        $this->api->answer('GET', '/api/v1/invoices', 200, A::list([M::invoice('invoice', ['overdue' => true, 'state' => 'partPaid', 'owed' => M::money(500)])], 'nextInvoices'));

        $page = $this->get('/admin/invoices?state=partPaid&type=byHand&overdue=yes&raisedFrom=2030-01-01&raisedBefore=2030-02-01&personId='.A::id('payer').'&bogus=1');

        self::assertAdminPage($page);
        $this->assertSame([
            'personId' => A::id('payer'), 'type' => 'byHand', 'state' => 'partPaid', 'raisedFrom' => '2030-01-01T05:00:00Z',
            'raisedBefore' => '2030-02-01T05:00:00Z', 'overdue' => 'true',
        ], $this->api->callsTo('GET', '/api/v1/invoices')[0]['query']);
        $page->assertSeeInOrder(['Invoice', 'Payer', 'Type', 'Due', 'Total', 'Owed', 'Status']);
        $page->assertSeeInOrder(['I-INVOIC', 'Sample Payer', 'Manual', '15 Jan 2030', '$15.00', '$5.00', 'Partially paid', 'Overdue']);
        $from = urlencode('/admin/invoices?personId='.A::id('payer').'&type=byHand&state=partPaid&overdue=yes&raisedFrom=2030-01-01&raisedBefore=2030-02-01');
        $page->assertSee('href="http://localhost/admin/invoices/'.A::id('invoice').'?from='.$from.'"', false);
        $page->assertSee('Showing the invoices of Sample Payer.');
        $this->assertSame(['$15.00'], PageCells::of($page, 'invoiceTotal'));
        $this->assertSame(['$5.00'], PageCells::of($page, 'invoiceOwed'));
        PageCells::assertNoneHolds($page, '1500');
        PageCells::assertNoneHolds($page, 'USD');
    }

    public function test_a_value_the_list_does_not_take_is_dropped_and_an_empty_list_says_so(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/invoices', 200, A::list([]));

        $this->get('/admin/invoices?state=lost&overdue=maybe&raisedFrom=yesterday')->assertSee('No invoice yet.');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/invoices')[0]['query']);
    }

    public function test_the_list_has_no_bar_so_it_draws_no_tour_and_loads_none_of_its_files(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/invoices', 200, A::list([]));

        $page = (string) $this->get('/admin/invoices')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-mh-tour', $page);
        $this->assertStringNotContainsString('tourStart', $page);
        $this->assertStringNotContainsString('/assets/tour.js', $page);
        $this->assertStringNotContainsString('driver.js', $page);
    }

    public function test_the_money_group_of_the_menu_holds_the_invoices_the_payments_and_the_disputes_in_order(): void
    {
        $this->signInHolding([...self::TREASURER, 'money.payment.list', 'money.dispute.view', 'members.person.list', 'members.plan.view', 'system.audit.view', 'system.log.view', 'members.agreement.manage']);
        $this->api->answer('GET', '/api/v1/invoices', 200, A::list([]));

        $page = $this->get('/admin/invoices');

        self::assertMenuEntryIn($page, 'Invoices', 'Financials');
        self::assertMenuEntryIn($page, 'Payments', 'Financials');
        self::assertMenuEntryIn($page, 'Disputes', 'Financials');
        self::assertMenuGroup($page, 'Financials', true);
        $page->assertSeeInOrder(['>Invoices<', '>Payments<', '>Disputes<'], false);
    }

    public function test_an_invoice_shows_its_lines_payments_and_what_is_owed_as_money_and_offers_what_the_role_may(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice', [
            'state' => 'partPaid', 'paid' => M::money(1000), 'owed' => M::money(500), 'tax' => M::money(105),
            'lines' => [M::invoiceLine('line', 1500, ['paid' => M::money(1000), 'owed' => M::money(500), 'state' => 'partPaid', 'adjusted' => M::money(0),
                'taxes' => [['id' => A::id('tax'), 'name' => 'Sales tax', 'rateMillionths' => 70000, 'amount' => M::money(105)]],
                'adjustments' => [['id' => A::id('adjust'), 'type' => 'waive', 'amount' => M::money(200), 'reason' => 'Already cracked.', 'createdAt' => A::MOMENT]]])],
            'payments' => [['paymentId' => A::id('payment'), 'reference' => 'P-PAYMEN', 'method' => 'cash', 'receivedOn' => M::DAY, 'amount' => M::money(1000)]],
        ]));

        $page = $this->get('/admin/invoices/'.A::id('invoice'));

        self::assertAdminPage($page);
        $page->assertSee('Invoice I-INVOIC')->assertSee('Partially paid');
        $page->assertSee('data-testid="owed">$5.00</dd>', false)->assertSee('data-testid="paid">$10.00</dd>', false);
        $page->assertSeeInOrder(['A replaced saw blade', 'Fee', 'Waived $2.00', 'Already cracked.', '$15.00', 'Sales tax $1.05', '$10.00', '$5.00', 'Partially paid', 'Adjust']);
        $page->assertSeeInOrder(['Payments', 'P-PAYMEN', 'Cash', '15 Jan 2030', '$10.00']);
        $page->assertSee('data-testid="recordPayment"', false)->assertSee('Charge $5.00 to Sample Payer&#039;s saved card?', false)->assertSee('Charge $5.00</button>', false);
        $page->assertDontSee('data-testid="stepping"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/invoices/'.A::id('invoice').'/neighbors'), 'Opened alone, the page makes one call.');
    }

    public function test_an_invoice_paid_offers_neither_a_payment_nor_a_charge_and_one_the_role_may_not_change_offers_nothing(): void
    {
        $this->signInHolding(['money.invoice.view']);
        $this->api->answer('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));

        $page = $this->get('/admin/invoices/'.A::id('invoice'));

        $page->assertOk()->assertDontSee('data-testid="recordPayment"', false)->assertDontSee('data-testid="chargeForm"', false)->assertDontSee('data-testid="adjustLine"', false);
    }

    public function test_opened_from_the_list_it_steps_to_its_neighbors_with_its_place_and_trusts_no_other_address(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));
        $this->api->answer('GET', '/api/v1/invoices/'.A::id('invoice').'/neighbors', 200, [
            'previous' => ['id' => A::id('before'), 'name' => 'I-BEFORE'], 'next' => ['id' => A::id('after'), 'name' => 'I-AFTERX'],
            'place' => 3, 'total' => 12, 'totalIsMore' => false, 'inList' => true,
        ]);
        $from = '/admin/invoices?state=open&overdue=no';

        $page = $this->get('/admin/invoices/'.A::id('invoice').'?from='.urlencode($from));
        $foreign = $this->get('/admin/invoices/'.A::id('invoice').'?from='.urlencode('https://elsewhere.example/admin/invoices?state=open'));
        $other = $this->get('/admin/invoices/'.A::id('invoice').'?from='.urlencode('/admin/people?state=open'));

        $this->assertSame(['state' => 'open', 'overdue' => 'false'], $this->api->callsTo('GET', '/api/v1/invoices/'.A::id('invoice').'/neighbors')[0]['query']);
        $page->assertSee('Previous: I-BEFORE')->assertSee('3 of 12')->assertSee('Next: I-AFTERX');
        $page->assertSee('href="http://localhost/admin/invoices/'.A::id('after').'?from='.urlencode($from).'"', false);
        $page->assertSee('href="/admin/invoices?state=open&amp;overdue=no"', false);
        $foreign->assertDontSee('data-testid="stepping"', false);
        $other->assertDontSee('data-testid="stepping"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/invoices/'.A::id('invoice').'/neighbors'), 'An address that is not this list\'s is not read.');
    }

    public function test_an_invoice_worked_out_of_its_list_says_so(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice', ['state' => 'paid', 'owed' => M::money(0)]));
        $this->api->answer('GET', '/api/v1/invoices/'.A::id('invoice').'/neighbors', 200, ['previous' => null, 'next' => null, 'place' => null, 'total' => 4, 'totalIsMore' => false, 'inList' => false]);

        $this->get('/admin/invoices/'.A::id('invoice').'?from='.urlencode('/admin/invoices?state=open'))->assertSee('This invoice is no longer in the list.');
    }

    public function test_raising_an_invoice_names_the_person_sends_the_lines_typed_and_goes_on_to_the_invoice(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $form = $this->get('/admin/people/'.A::id('payer').'/invoices/new');
        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Create an invoice for Sample Payer', 'Line 1', 'Type', 'Description', 'Amount before tax, in USD', 'Line 2, if there is one', 'Reason', 'Due on', 'Create the invoice']);
        $form->assertSee('<option value="fee"', false)->assertSee('<option value="materialsFee"', false)
            ->assertDontSee('noShowFee')->assertDontSee('No-show fee')->assertDontSee('blocksRegistrations')->assertDontSee('Block new registrations');

        $path = '/api/v1/invoices';
        $this->sendThroughReauthentication('POST', $path, 201, M::invoice('raised'), '/admin/people/'.A::id('payer').'/invoices/new', 'POST', '/admin/people/'.A::id('payer').'/invoices', [
            'lines' => [['type' => 'materialsFee', 'words' => 'Acrylic sheet', 'amount' => '12.5'], ['type' => 'fee', 'words' => '', 'amount' => ''], ['type' => 'fee', 'words' => 'Blade', 'amount' => '3']],
            'reason' => 'Used in class.', 'dueOn' => '2030-02-01', 'currency' => 'USD', 'idempotencyKey' => str_repeat('a', 32),
        ], 'raiseInvoice', []);

        $this->assertSame([
            'personId' => A::id('payer'),
            'lines' => [['type' => 'materialsFee', 'words' => 'Acrylic sheet', 'amount' => ['amount' => 1250, 'currency' => 'USD']], ['type' => 'fee', 'words' => 'Blade', 'amount' => ['amount' => 300, 'currency' => 'USD']]],
            'reason' => 'Used in class.', 'dueOn' => '2030-02-01',
        ], $this->api->callsTo('POST', $path)[1]['body']);
        $this->assertSame('Invoice I-RAISED is created, and Sample Payer is told of it.', session('admin.done'));
    }

    public function test_an_invoice_due_today_sends_no_day(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('POST', '/api/v1/invoices', 201, M::invoice('raised'));

        $this->post('/admin/people/'.A::id('payer').'/invoices', ['lines' => [['type' => 'fee', 'words' => 'A replaced saw blade', 'amount' => '10']], 'reason' => 'A blade broken in use.', 'dueOn' => '', 'currency' => 'USD'])
            ->assertRedirect('http://localhost/admin/invoices/'.A::id('raised'));

        $this->assertSame(['personId' => A::id('payer'), 'lines' => [['type' => 'fee', 'words' => 'A replaced saw blade', 'amount' => ['amount' => 1000, 'currency' => 'USD']]], 'reason' => 'A blade broken in use.'],
            $this->api->callsTo('POST', '/api/v1/invoices')[0]['body']);
    }

    public function test_a_line_with_no_amount_is_marked_and_a_role_that_may_not_raise_is_refused_in_the_apis_words(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $form = '/admin/people/'.A::id('payer').'/invoices/new';

        $this->assertBackWithRefusal($this->post('/admin/people/'.A::id('payer').'/invoices', ['lines' => [['type' => 'fee', 'words' => 'Blade', 'amount' => '']], 'reason' => 'x', 'currency' => 'USD']), $form,
            'Nothing was sent. Correct the fields marked.', 'raiseInvoice-lines-0-amount');
        $this->assertBackWithRefusal($this->post('/admin/people/'.A::id('payer').'/invoices', ['lines' => [], 'reason' => 'x', 'currency' => 'USD']), $form,
            'Nothing was sent. Correct the fields marked.', 'raiseInvoice-lines-0-words');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/invoices'));

        $this->api->answer('POST', '/api/v1/invoices', 403, A::refusal('permissionMissing', 'Your role raises invoices for events only. Ask the treasurer.', permission: 'money.invoice.raise'));
        $this->assertBackWithRefusal($this->post('/admin/people/'.A::id('payer').'/invoices', ['lines' => [['type' => 'fee', 'words' => 'Dues', 'amount' => '50']], 'reason' => 'x', 'currency' => 'USD']), $form,
            'Your role raises invoices for events only. Ask the treasurer.');
    }

    public function test_charging_the_saved_card_is_its_own_step_and_goes_on_to_the_charge_to_wait_for_it(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/invoices/'.A::id('invoice').'/savedMethodCharges';
        $from = '/admin/invoices/'.A::id('invoice');

        $again = $this->sendThroughReauthentication('POST', $path, 202, M::charge('charge', ['state' => 'ordered', 'settledAt' => null, 'paymentId' => null]), $from, 'POST', $from.'/charge',
            ['idempotencyKey' => str_repeat('b', 32)], 'payInvoiceWithSavedMethod', ['invoiceId' => A::id('invoice')]);

        $again->assertRedirect('http://localhost/admin/charges/'.A::id('charge'));
        $this->assertSame(str_repeat('b', 32), $this->api->callsTo('POST', $path)[1]['headers']['Idempotency-Key']);
        $this->assertSame('The saved card is being charged. This page says when the payment company has answered.', session('admin.done'));
    }

    public function test_a_charge_a_role_may_not_make_is_refused_beside_its_box_in_the_apis_words(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/invoices/'.A::id('invoice').'/savedMethodCharges';
        $this->api->answer('POST', $path, 403, A::refusal('permissionMissing', 'Your role charges saved cards for membership only.', permission: 'money.invoice.pay'));
        $this->api->answer('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));

        $this->from('/admin/invoices/'.A::id('invoice'))->post('/admin/invoices/'.A::id('invoice').'/charge', ['idempotencyKey' => str_repeat('c', 32)]);
        $page = $this->get('/admin/invoices/'.A::id('invoice'));

        $page->assertSee('Your role charges saved cards for membership only.');
        $this->assertMatchesRegularExpression('/id="chargeInvoice"[^>]*\sopen\s*>/', (string) $page->getContent());
    }

    public function test_adjusting_a_line_sends_the_type_the_amount_in_minor_units_and_the_reason(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));
        $form = $this->get('/admin/invoices/'.A::id('invoice').'/lines/'.A::id('line').'/adjust');
        $form->assertSee('Adjust A replaced saw blade')->assertSee('It charges $15.00, and $15.00 is still owed.')->assertSeeInOrder(['Waive it', 'Void it', 'Amount, in USD', 'Reason', 'Adjust the line']);

        $path = '/api/v1/invoices/'.A::id('invoice').'/adjustments';
        $this->sendThroughReauthentication('POST', $path, 201, M::invoice('invoice'), '/admin/invoices/'.A::id('invoice').'/lines/'.A::id('line').'/adjust', 'POST', '/admin/invoices/'.A::id('invoice').'/lines/'.A::id('line').'/adjustments',
            ['type' => 'void', 'amount' => '15', 'reason' => 'Charged twice.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('d', 32)], 'adjustInvoice', ['invoiceId' => A::id('invoice')]);

        $this->assertSame(['type' => 'void', 'lineId' => A::id('line'), 'amount' => ['amount' => 1500, 'currency' => 'USD'], 'reason' => 'Charged twice.'], $this->api->callsTo('POST', $path)[1]['body']);
        $this->assertSame('The amount is voided.', session('admin.done'));
    }

    public function test_an_adjustment_of_a_line_the_invoice_lacks_is_not_found_and_one_refused_is_in_the_apis_words(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));
        $this->get('/admin/invoices/'.A::id('invoice').'/lines/'.A::id('nothing').'/adjust')->assertNotFound();

        $this->api->answer('POST', '/api/v1/invoices/'.A::id('invoice').'/adjustments', 409, A::refusal('refundUnderWay', 'A refund of this line is under way. Adjust it once the refund is settled.'));
        $this->assertBackWithRefusal($this->post('/admin/invoices/'.A::id('invoice').'/lines/'.A::id('line').'/adjustments', ['type' => 'void', 'amount' => '1', 'reason' => 'x', 'currency' => 'USD']),
            '/admin/invoices/'.A::id('invoice').'/lines/'.A::id('line').'/adjust', 'A refund of this line is under way. Adjust it once the refund is settled.');
    }

    public function test_a_payment_made_outside_is_recorded_with_its_method_day_and_note(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->answer('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));
        $form = $this->get('/admin/invoices/'.A::id('invoice').'/payment');
        $form->assertSeeInOrder(['Record a payment on invoice I-INVOIC', '$15.00 is owed', 'Cash', 'Check', 'Bank transfer', 'Amount, in USD', 'The day it was received', 'Note', 'Record the payment'])->assertSee('value="15.00"', false);

        $path = '/api/v1/invoices/'.A::id('invoice').'/outsidePayments';
        $this->sendThroughReauthentication('POST', $path, 201, M::payment('recorded', ['method' => 'check']), '/admin/invoices/'.A::id('invoice').'/payment', 'POST', '/admin/invoices/'.A::id('invoice').'/outsidePayments',
            ['method' => 'check', 'amount' => '15.00', 'receivedOn' => '2030-01-14', 'note' => 'Check 1042.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('e', 32)], 'recordOutsidePayment', ['invoiceId' => A::id('invoice')]);

        $this->assertSame(['method' => 'check', 'amount' => ['amount' => 1500, 'currency' => 'USD'], 'receivedOn' => '2030-01-14', 'note' => 'Check 1042.'], $this->api->callsTo('POST', $path)[1]['body']);
        $this->assertSame('Payment P-RECORD is recorded. Sample Payer is told of it.', session('admin.done'));
    }

    public function test_a_payment_with_no_method_or_day_is_marked_and_nothing_is_sent(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));

        $this->assertBackWithRefusal($this->post('/admin/invoices/'.A::id('invoice').'/outsidePayments', ['amount' => '15', 'currency' => 'USD']), '/admin/invoices/'.A::id('invoice').'/payment',
            'Nothing was sent. Correct the fields marked.', 'outsidePayment-receivedOn');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/invoices/'.A::id('invoice').'/outsidePayments'));
    }
}
