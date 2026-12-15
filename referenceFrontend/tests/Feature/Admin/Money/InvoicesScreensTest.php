<?php

declare(strict_types=1);

namespace Tests\Feature\Admin\Money;

use App\ApiClient\PermissionKey;
use App\Http\Controllers\Admin\Money\Invoices\ChargeInvoice;
use App\Http\Controllers\Admin\Money\Invoices\InvoiceList;
use App\Support\Admin\Lists\ListRegistry;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Feature\Admin\AdminScreenTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\InPlace;
use Tests\Support\PageCells;

/**
 * The admin's invoices (docs/design.md PAY-5, PAY-12, PAY-19, ADM-1, D268, W-15), with the client faked:
 * the list drawn from what it declares, under the list's bar, with Status, Type, Overdue and Created shown
 * from the start, each day sent as the moment it begins, the payer set elsewhere and said in a line, the
 * built-in views, a mended address, Export in the header, and each row carrying the list's address; one
 * invoice with its lines, what paid each and what is owed, every amount drawn as money, the legal name it
 * keeps where the answer gives it, who it was raised for where it passed to a new payer, stepping through
 * the list it was opened from above its head, or Back alone; raising an invoice by hand and charging it as a step of its own, each refused in the
 * API's words where the role may not; a line adjusted; a payment made outside recorded; and the money
 * group of the menu.
 */
final class InvoicesScreensTest extends AdminScreenTestCase
{
    /** Everything the treasurer does with invoices. */
    private const array TREASURER = ['money.invoice.view', 'money.invoice.view', 'money.invoice.create', 'money.invoiceAdjustment.create', 'money.invoice.pay', 'money.checkout.create', 'money.payment.create', 'money.payment.view', 'money.charge.view', 'money.refundOrder.view', 'money.account.view'];

    /** The organization's time zone in the tests of days, so a day and the moment it begins differ. */
    private const string ZONE = 'America/New_York';

    public function test_the_invoices_screen_registers_its_lists_declaration(): void
    {
        $this->assertEquals(InvoiceList::declaration(), app(ListRegistry::class)->named(InvoiceList::ROUTE, InvoiceList::OPERATION));
    }

    public function test_the_list_asks_the_api_its_filters_with_each_day_as_its_moment_and_each_row_carries_the_lists_address(): void
    {
        $this->signInHolding(self::TREASURER, self::ZONE);
        $this->api->respond('GET', '/api/v1/invoices', 200, A::list([M::invoice('invoice', ['overdue' => true, 'state' => 'partPaid', 'owed' => M::money(500)])], 'nextInvoices'));

        $page = $this->get('/admin/invoices?state=partPaid&type=byHand&overdue=yes&raisedFrom=2030-01-01&raisedBefore=2030-02-01&personId='.A::id('payer'));

        self::assertAdminPage($page);
        $this->assertSame([
            'personId' => A::id('payer'), 'type' => 'byHand', 'state' => 'partPaid', 'raisedFrom' => '2030-01-01T05:00:00Z',
            'raisedBefore' => '2030-02-01T05:00:00Z', 'overdue' => 'true', 'returnTotalSize' => 'true',
        ], $this->api->callsTo('GET', '/api/v1/invoices')[0]['query'], 'A day is the moment it begins in the organization\'s time zone.');
        $page->assertSeeInOrder(['Invoice', 'Payer', 'Type', 'Due', 'Total', 'Owed', 'Status']);
        $page->assertSeeInOrder(['I-INVOIC', 'Sample Payer', 'Manual', '15 Jan 2030', '$15.00', '$5.00', 'Partially paid', 'Overdue']);
        $from = urlencode('/admin/invoices?state=partPaid&type=byHand&overdue=yes&raisedFrom=2030-01-01&raisedBefore=2030-02-01&personId='.A::id('payer'));
        $page->assertSee('href="http://localhost/admin/invoices/'.A::id('invoice').'?from='.$from.'"', false);
        $page->assertSee('href="http://localhost/admin/invoices?state=partPaid&amp;type=byHand&amp;overdue=yes&amp;raisedFrom=2030-01-01&amp;raisedBefore=2030-02-01&amp;personId='.A::id('payer').'&amp;cursor=nextInvoices"', false);
        $this->assertSame(['$15.00'], PageCells::of($page, 'invoiceTotal'));
        $this->assertSame(['$5.00'], PageCells::of($page, 'invoiceOwed'));
        PageCells::assertNoneHolds($page, '1500');
        PageCells::assertNoneHolds($page, 'USD');
    }

    public function test_status_type_overdue_and_created_are_on_the_bar_from_the_start_not_set(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/invoices', 200, A::list([]));

        $html = (string) $this->get('/admin/invoices')->assertOk()->getContent();

        $this->assertSame(['returnTotalSize' => 'true'], $this->api->callsTo('GET', '/api/v1/invoices')[0]['query'], 'Nothing narrows the list that its address does not say.');
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/invoices'));
        $this->assertSame([['reportKey' => 'invoiceList', 'mine' => 'false', 'limit' => '200']], array_column($this->api->callsTo('GET', '/api/v1/savedViews'), 'query'), 'The page reads the invoices and the saved views of their report.');
        $form = self::between($html, '<form method="get" action="http://localhost/admin/invoices"', '</form>');
        foreach (['state' => 'Status', 'type' => 'Type', 'overdue' => 'Overdue', 'raisedFrom' => 'Created'] as $field => $label) {
            $this->assertMatchesRegularExpression('#data-testid="pill-'.$field.'".*?<summary class="btn mh-btn--soft mh-pill">'.$label.'<#s', $form, $label.' is shown, not set.');
        }
        $this->assertLessThan(strpos($form, 'pill-type'), strpos($form, 'pill-state'));
        $this->assertLessThan(strpos($form, 'pill-overdue'), strpos($form, 'pill-type'));
        $this->assertLessThan(strpos($form, 'pill-raisedFrom'), strpos($form, 'pill-overdue'));
        $this->assertMatchesRegularExpression('#name="state" value="open"\s*>\s*<span>Unpaid</span>#', $form, 'Status in the words of the invoices.');
        $this->assertMatchesRegularExpression('#name="type" value="byHand"\s*>\s*<span>Manual</span>#', $form);
        $this->assertMatchesRegularExpression('#name="raisedBefore" value="">#', $form);
        foreach (['data-testid="listSearch"', 'data-testid="sort"', 'data-testid="addFilter"', 'pill-personId', 'name="personId"', 'data-testid="payerFilter"', 'data-testid="clearAll"'] as $none) {
            $this->assertStringNotContainsString($none, $html, 'No search, no order, nothing under Add filter, and no payer.');
        }
        foreach (['data-testid="invoiceChips"', 'data-testid="invoiceFilters"', 'data-testid="savedViews"'] as $gone) {
            $this->assertStringNotContainsString($gone, $html);
        }
        $this->assertStringContainsString('<script src="/assets/listBar.js?v=', $html);
        $this->assertStringContainsString('data-mh-tour', $html, 'The bar draws its guided tour.');
    }

    public function test_the_payer_set_elsewhere_has_no_pill_is_carried_by_apply_kept_by_clear_all_and_said_in_a_line_that_clears_it(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/invoices', 200, A::list([M::invoice('invoice')]));
        $payer = A::id('payer');

        $html = (string) $this->get('/admin/invoices?state=open&personId='.$payer)->assertOk()->getContent();

        $this->assertStringNotContainsString('pill-personId', $html);
        $this->assertStringNotContainsString('more-personId', $html);
        $this->assertStringContainsString('<input type="hidden" name="personId" value="'.$payer.'">', self::between((string) strstr($html, 'data-testid="listBar"'), '<form method="get"', '</form>'), 'Apply keeps the payer.');
        $this->assertStringContainsString('href="http://localhost/admin/invoices?personId='.$payer.'" data-mh-tour-target="barClearAll" data-mh-target="listBar listResults" data-testid="clearAll"', $html, 'Clear all keeps the payer.');
        $this->assertMatchesRegularExpression('#data-testid="payerFilter">\s*Showing the invoices of Sample Payer\.\s*<a href="http://localhost/admin/invoices\?state=open" data-mh-target="listElsewhere listBar listResults">Show everyone.s</a>#', $html);
        $this->assertStringContainsString('href="http://localhost/admin/invoices?overdue=yes&amp;personId='.$payer.'&amp;view=built-in-overdue"', $html, 'A built-in view keeps the payer.');
    }

    public function test_each_built_in_view_is_a_link_and_the_button_names_the_view_open(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/invoices', 200, A::list([]));

        $plain = (string) $this->get('/admin/invoices')->assertOk()->getContent();
        $unpaid = (string) $this->get('/admin/invoices?state=open')->assertOk()->getContent();
        $overdue = (string) $this->get('/admin/invoices?overdue=yes&personId='.A::id('payer'))->assertOk()->getContent();

        $views = self::between($plain, 'data-testid="views"', '</details>');
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">Views<', $views);
        foreach (['?state=open&amp;view=built-in-unpaid" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">Unpaid', '?state=partPaid&amp;view=built-in-partially-paid" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">Partially paid', '?overdue=yes&amp;view=built-in-overdue" data-mh-target="listBar listResults" aria-describedby="listBarBuiltIn">Overdue'] as $view) {
            $this->assertStringContainsString('<a class="dropdown-item" href="http://localhost/admin/invoices'.$view.'<span class="mh-bar__builtIn" title="Built-in view.', $views);
        }
        $this->assertLessThan(strpos($views, '>Partially paid<'), strpos($views, '>Unpaid<'));
        $this->assertLessThan(strpos($views, '>Overdue<'), strpos($views, '>Partially paid<'));
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">View: Unpaid<', $unpaid);
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">View: Overdue<', $overdue, 'A view is open with the payer beside it.');
    }

    public function test_an_address_the_reader_mends_is_answered_with_a_redirect_before_anything_is_read(): void
    {
        $this->signInHolding(self::TREASURER);

        $this->get('/admin/invoices?state=lost&overdue=maybe&raisedFrom=yesterday&type=&bogus=1')->assertStatus(303)->assertRedirect('http://localhost/admin/invoices');
        $this->get('/admin/invoices?savedViewId='.A::id('mine').'&state=open')->assertStatus(303)->assertRedirect('http://localhost/admin/invoices?state=open');

        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/invoices'), 'The list is asked only at the address as mended.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/savedViews'), 'Nothing is read for the bar of an address to mend.');
    }

    public function test_a_filter_on_a_field_the_caller_is_not_shown_is_dropped_from_the_address_and_drawn_disabled_on_the_bar(): void
    {
        $this->signInHolding(['money.invoice.view']);
        $this->api->respond('GET', '/api/v1/invoices', 200, A::list([]));

        $this->get('/admin/invoices?state=open&personId='.A::id('payer'))->assertStatus(303)->assertRedirect('http://localhost/admin/invoices');
        $html = (string) $this->get('/admin/invoices')->assertOk()->getContent();

        $this->assertDoesNotMatchRegularExpression('#<details class="dropdown mh-dropdown" data-testid="pill-#', $html, 'Every filter asks to see accounts, so is drawn disabled.');
        $this->assertStringContainsString('class="mh-pill mh-pill--disabled" disabled', $html);
        $this->assertStringContainsString('data-testid="builtInViewDisabled">Unpaid<', $html, 'So is every built-in view.');
        $this->assertSame([['returnTotalSize' => 'true']], array_column($this->api->callsTo('GET', '/api/v1/invoices'), 'query'));
    }

    public function test_a_saved_views_moments_come_back_as_its_days_and_save_as_new_view_saves_them_as_moments(): void
    {
        $this->signInHolding(self::TREASURER, self::ZONE);
        $this->api->fallback('GET', '/api/v1/invoices', 200, A::list([]));
        $this->api->fallback('GET', '/api/v1/savedViews', 200, A::list([self::savedView('mine', ['raisedFrom' => '2030-01-01T05:00:00Z', 'overdue' => 'true'])]));

        $html = (string) $this->get('/admin/invoices')->assertOk()->getContent();
        $this->assertStringContainsString('href="http://localhost/admin/invoices?overdue=yes&amp;raisedFrom=2030-01-01&amp;view='.A::id('mine').'" data-mh-target="listBar listResults">Unpaid and late</a>', $html);
        $open = (string) $this->get('/admin/invoices?overdue=yes&raisedFrom=2030-01-01')->assertOk()->getContent();
        $this->assertStringContainsString('<summary class="btn mh-btn--soft">View: Unpaid and late<', $open);

        $this->api->respond('POST', '/api/v1/savedViews', 201, self::savedView('made', ['raisedFrom' => '2030-01-01T05:00:00Z']));
        $this->post('/admin/listViews', ['name' => 'From the new year', 'shared' => '1', 'from' => '/admin/invoices?raisedFrom=2030-01-01&personId='.A::id('payer'), 'idempotencyKey' => str_repeat('v', 20)])->assertRedirect();

        $this->assertSame(['reportKey' => 'invoiceList', 'name' => 'From the new year', 'shared' => true, 'parameters' => ['raisedFrom' => '2030-01-01T05:00:00Z', 'personId' => A::id('payer')]], $this->api->callsTo('POST', '/api/v1/savedViews')[0]['body']);
    }

    public function test_every_control_is_drawn_for_who_may_open_the_list_and_no_export(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/invoices', 200, A::list([]));

        $html = (string) $this->get('/admin/invoices')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-testid="exportForm"', $html, 'The invoices are not exported from their page.');
        $this->assertMatchesRegularExpression('#<a class="dropdown-item" href="[^"]+" data-mh-modal data-mh-page data-mh-bar-save data-testid="saveAsNewView">Save as new view…</a>#', $html, 'Every person who may open the list keeps views of it.');
        $this->assertControlsDisabledNotLeftOut('/admin/invoices', [PermissionKey::MoneyInvoiceView, PermissionKey::MoneyAccountView], function (): void {
            $this->api->respond('GET', '/api/v1/invoices', 200, A::list([M::invoice('invoice')]));
        });
    }

    public function test_the_money_group_of_the_menu_holds_the_disputes_the_invoices_and_the_payments_in_alphabetical_order(): void
    {
        $this->signInHolding([...self::TREASURER, 'money.charge.view', 'money.payment.view', 'money.refundOrder.view', 'money.dispute.view', 'members.person.identify', 'members.personList.view', 'members.plan.view', 'system.auditEntry.view', 'system.logEntry.view', 'messages.documentSigning.delete', 'messages.documentSigning.edit']);
        $this->api->respond('GET', '/api/v1/invoices', 200, A::list([]));

        $page = $this->get('/admin/invoices');

        self::assertMenuEntryIn($page, 'Invoices', 'Financials');
        self::assertMenuEntryIn($page, 'Payments', 'Financials');
        self::assertMenuEntryIn($page, 'Disputes', 'Financials');
        self::assertMenuGroup($page, 'Financials', true);
        $page->assertSeeInOrder(['>Disputes<', '>Invoices<', '>Payments<'], false);
    }

    public function test_an_invoice_shows_its_lines_payments_and_what_is_owed_as_money_and_offers_what_the_role_may(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice', [
            'state' => 'partPaid', 'paid' => M::money(1000), 'owed' => M::money(500), 'tax' => M::money(105),
            'lines' => [M::invoiceLine('line', 1500, ['paid' => M::money(1000), 'owed' => M::money(500), 'state' => 'partPaid', 'adjusted' => M::money(0),
                'taxes' => [['id' => A::id('tax'), 'etag' => '"r12cfac1f7545610d3b46fe9899f155cd"', 'name' => 'Sales tax', 'rateMillionths' => 70000, 'amount' => M::money(105)]],
                'adjustments' => [['id' => A::id('adjust'), 'etag' => '"r076d36eaab9888adf59c4efd946edf82"', 'invoiceId' => A::id('invoice'), 'lineId' => A::id('line'), 'type' => 'waive', 'amount' => M::money(200), 'reason' => 'Already cracked.', 'createdAt' => A::MOMENT]]])],
            'payments' => [['paymentId' => A::id('payment'), 'reference' => 'P-PAYMEN', 'method' => 'cash', 'receivedOn' => M::DAY, 'amount' => M::money(1000)]],
        ]));

        $page = $this->get('/admin/invoices/'.A::id('invoice'));

        self::assertAdminPage($page);
        $page->assertSee('Invoice I-INVOIC')->assertSee('Partially paid');
        $page->assertSee('data-testid="glanceFigure">$5.00 due</p>', false);
        $page->assertSeeInOrder(['data-testid="invoiceDocument"', 'A replaced saw blade', 'Fee', 'Waived $2.00 on', 'Already cracked.', '$10.00 paid, $5.00 owed', '$15.00', 'Adjust', 'Sales tax (7%)', '$1.05'], false);
        $page->assertSeeInOrder(['Payments received', '15 Jan 2030', 'href="'.url('/admin/payments/'.A::id('payment')).'">P-PAYMEN</a>', 'Cash', '$10.00'], false);
        $page->assertSee('data-testid="recordPayment"', false)->assertSee('Charge $5.00 to Sample Payer&#039;s saved card?', false)->assertSee('Charge $5.00</button>', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/invoices/'.A::id('invoice').'/neighbors'), 'Opened alone, the page makes one call.');
    }

    public function test_an_invoice_paid_offers_neither_a_payment_nor_a_charge_and_one_the_role_may_not_change_draws_adjust_disabled(): void
    {
        $this->signInHolding(['money.invoice.view']);
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice', ['state' => 'paid', 'paid' => M::money(1500), 'owed' => M::money(0)]));

        $page = $this->get('/admin/invoices/'.A::id('invoice'));

        $page->assertOk()->assertDontSee('data-testid="recordPayment"', false)->assertDontSee('data-testid="chargeForm"', false);
        self::assertControlDisabled($page, 'adjustLine');
    }

    public function test_an_invoice_owed_draws_record_a_payment_and_the_charge_disabled_for_a_role_that_may_not(): void
    {
        $this->signInHolding(['money.invoice.view']);
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice', ['owed' => M::money(500)]));

        $page = $this->get('/admin/invoices/'.A::id('invoice'));

        self::assertControlDisabled($page, 'recordPayment');
        self::assertControlDisabled($page, 'chargeForm');
        $this->assertControlsDisabledNotLeftOut('/admin/invoices/'.A::id('invoice'), [PermissionKey::MoneyInvoiceView], function (): void {
            $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice', ['owed' => M::money(500)]));
        });
    }

    public function test_the_payer_of_an_invoice_owed_is_offered_the_charge_without_the_permission(): void
    {
        $this->signInHolding(['money.invoice.view']);
        $own = ['id' => $this->personId, 'etag' => self::SAMPLE_TAG, 'name' => self::ACCOUNT_NAME];
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice', ['owed' => M::money(500), 'payer' => $own]));

        $page = $this->get('/admin/invoices/'.A::id('invoice'))->assertOk();

        $page->assertSee('<details class="mh-confirm-action" id="chargeInvoice"', false);
        self::assertControlDisabled($page, 'recordPayment');
    }

    public function test_an_invoice_that_passed_to_a_new_payer_says_who_it_was_raised_for_and_who_owes_it_now(): void
    {
        $this->signInHolding([...self::TREASURER, 'members.person.view']);
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice', [
            'reassigned' => true, 'raisedFor' => ['id' => A::id('former'), 'etag' => '"rb80302d638b6580683f9357cafd6ee14"', 'legalName' => 'Former Payer'],
        ]));

        $page = $this->get('/admin/invoices/'.A::id('invoice'));

        $page->assertOk()->assertSee('data-testid="invoiceReassigned">Raised for Former Payer. Now owed by <a href="'.url('/admin/people/'.A::id('payer')).'">Sample Payer</a>.</p>', false);
    }

    public function test_an_invoice_that_passed_to_a_new_payer_and_owes_nothing_says_who_paid_it(): void
    {
        $this->signInHolding([...self::TREASURER, 'members.person.view']);
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice', [
            'reassigned' => true, 'raisedFor' => ['id' => A::id('former'), 'etag' => '"rb80302d638b6580683f9357cafd6ee14"', 'legalName' => 'Former Payer'], 'state' => 'paid', 'paid' => M::money(1500), 'owed' => M::money(0),
        ]));

        $page = $this->get('/admin/invoices/'.A::id('invoice'));

        $page->assertOk()->assertSee('data-testid="invoiceReassigned">Raised for Former Payer. Paid by <a href="'.url('/admin/people/'.A::id('payer')).'">Sample Payer</a>.</p>', false);
    }

    public function test_an_invoice_that_passed_to_a_new_payer_says_another_person_where_the_name_is_not_given(): void
    {
        $this->signInHolding(['money.invoice.view', 'members.person.view']);
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice', ['reassigned' => true]));

        $page = $this->get('/admin/invoices/'.A::id('invoice'));

        $page->assertOk()->assertSee('data-testid="invoiceReassigned">Raised for another person. Now owed by <a href="'.url('/admin/people/'.A::id('payer')).'">Sample Payer</a>.</p>', false);
    }

    public function test_an_invoice_that_did_not_pass_to_a_new_payer_says_nothing_of_it(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice', ['raisedFor' => ['id' => A::id('payer'), 'etag' => '"rf1f506e8b38359825a71c619cb1b0d9e"', 'legalName' => 'Sample Payer']]));

        $page = $this->get('/admin/invoices/'.A::id('invoice'));

        $page->assertOk()->assertDontSee('data-testid="invoiceReassigned"', false)->assertDontSee('Raised for');
    }

    public function test_an_invoice_says_billed_to_the_legal_name_it_keeps_where_the_answer_gives_it_and_nothing_where_it_does_not(): void
    {
        $this->signInHolding([...self::TREASURER, 'members.person.view']);
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice', ['raisedFor' => ['id' => A::id('payer'), 'etag' => '"rf1f506e8b38359825a71c619cb1b0d9e"', 'legalName' => 'Sample Legal Payer']]));
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('other'), 200, M::invoice('other'));

        $named = $this->get('/admin/invoices/'.A::id('invoice'));
        $unnamed = $this->get('/admin/invoices/'.A::id('other'));

        $named->assertOk()->assertSeeInOrder(['data-testid="invoiceBillTo">Sample Legal Payer</p>', 'data-testid="payer">Sample Payer</a></span></dd>', '<dt>Billed to</dt><dd data-testid="billedTo">Sample Legal Payer</dd>', '<dt>Type</dt>'], false);
        $unnamed->assertSee('data-testid="invoiceBillTo">Sample Payer</p>', false);
        $unnamed->assertOk()->assertSee('data-testid="payer">Sample Payer</a></span></dd>', false)->assertDontSee('<dt>Billed to</dt>', false)->assertDontSee('data-testid="billedTo"', false);
    }

    public function test_the_at_a_glance_column_leads_with_the_amount_due_and_holds_the_details_and_the_corrections_the_document_does_not(): void
    {
        $this->signInHolding([...self::TREASURER, 'members.person.view']);
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice', [
            'state' => 'partPaid', 'overdue' => true, 'paid' => M::money(1000), 'owed' => M::money(500), 'tax' => M::money(105), 'creditApplied' => M::money(0), 'amountDue' => M::money(500),
            'raisedFor' => ['id' => A::id('payer'), 'etag' => '"rf1f506e8b38359825a71c619cb1b0d9e"', 'legalName' => 'Sample Legal Payer'],
            'lines' => [M::invoiceLine('line', 1500, ['adjustments' => [['id' => A::id('adjust'), 'etag' => '"r076d36eaab9888adf59c4efd946edf82"', 'invoiceId' => A::id('invoice'), 'lineId' => A::id('line'), 'type' => 'waive', 'amount' => M::money(200), 'reason' => 'Already cracked.', 'createdAt' => A::MOMENT]]])],
            'payments' => [['paymentId' => A::id('payment'), 'reference' => 'P-PAYMEN', 'method' => 'cash', 'receivedOn' => M::DAY, 'amount' => M::money(1000)]],
        ]));
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('other'), 200, M::invoice('other', ['state' => 'paid', 'paid' => M::money(1500), 'owed' => M::money(0)]));

        $html = (string) $this->get('/admin/invoices/'.A::id('invoice'))->assertOk()->getContent();
        $paid = (string) $this->get('/admin/invoices/'.A::id('other'))->assertOk()->getContent();

        $this->assertStringContainsString('data-testid="recordAsideLead"', $html, 'The cards stand in the lead, above the document on a phone.');
        $lead = InPlace::part($html, 'invoiceGlance');
        $this->assertMatchesRegularExpression('#data-testid="glanceStatus">Overdue</span>.*data-testid="glanceFigure">\$5.00 due</p>.*data-testid="glanceUnder">Due 15 Jan 2030 · of \$15.00</p>#s', $lead);
        $summary = InPlace::part($html, 'invoiceGlanceSummary');
        $this->assertSame(['Payer', 'Billed to', 'Type', 'Reason', 'Raised'], self::terms($summary), 'The figures are the document\'s, and not said again.');
        $this->assertMatchesRegularExpression('#data-testid="glanceRaised"><time[^>]*>[^<]+</time>\s+·\s+by billing\s*</dd>#', $summary);
        $this->assertMatchesRegularExpression('#data-testid="adjustment">Waived \$2.00 of A replaced saw blade: Already cracked.<span class="d-block text-secondary small"><time[^>]*>[^<]+</time>\s*</span></li>#', InPlace::part($html, 'invoiceGlanceCorrections'));
        $this->assertStringContainsString('data-testid="glanceFigure">Paid in full</p>', InPlace::part($paid, 'invoiceGlance'));
        $this->assertSame(['Payer', 'Type', 'Reason', 'Raised'], self::terms(InPlace::part($paid, 'invoiceGlanceSummary')), 'Billed to is left out where the read does not give it.');
        $this->assertStringContainsString('data-testid="noCorrections">None.</p>', InPlace::part($paid, 'invoiceGlanceCorrections'));
    }

    /**
     * The terms of a description list, in order.
     *
     * @param  string  $html  The markup that holds it.
     * @return list<string>
     */
    private static function terms(string $html): array
    {
        preg_match_all('#<dt>([^<]+)</dt>#', $html, $found);

        return $found[1];
    }

    public function test_opened_from_the_list_it_steps_through_it_with_the_same_filters_above_its_head(): void
    {
        $this->signInHolding(self::TREASURER, self::ZONE);
        $this->api->fallback('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice').'/neighbors', 200, [
            'etag' => '"r5e60bd7bdb58f0dcdacfb596dd0b09fe"',
            'previous' => ['id' => A::id('before'), 'etag' => '"rda7bc929732e02dc8155fc071769aad8"', 'name' => 'I-BEFORE'], 'next' => null,
            'place' => 3, 'totalSize' => 12, 'totalSizeIsMore' => false, 'inList' => true,
        ]);
        $from = '/admin/invoices?state=open&overdue=no&raisedFrom=2030-01-01&personId='.A::id('payer').'&cursor=pageTwo';

        $html = (string) $this->get('/admin/invoices/'.A::id('invoice').'?from='.rawurlencode($from))->assertOk()->getContent();

        $this->assertSame(['personId' => A::id('payer'), 'state' => 'open', 'raisedFrom' => '2030-01-01T05:00:00Z', 'overdue' => 'false'], $this->api->callsTo('GET', '/api/v1/invoices/'.A::id('invoice').'/neighbors')[0]['query'], 'The neighbors are asked with the list\'s filters, the payer among them, and no page.');
        $steps = self::between($html, 'data-testid="stepping"', '</nav>');
        $this->assertStringContainsString('href="'.e($from).'" title="Back to the list" data-testid="back"', $steps, 'Back to the list as it stands.');
        $this->assertStringContainsString('href="http://localhost/admin/invoices/'.A::id('before').'?from='.rawurlencode($from).'" rel="prev"', $steps);
        $this->assertStringContainsString('Previous result: I-BEFORE', $steps);
        $this->assertStringContainsString('<span class="btn btn-outline-secondary disabled" aria-disabled="true" title="Next result" data-testid="next">', $steps, 'At the end Next is drawn disabled.');
        $this->assertStringContainsString('data-testid="place">3 of 12</span>', $steps);
        $this->assertLessThan(strpos($html, 'Invoice I-INVOIC</h'), strpos($html, 'data-testid="stepping"'), 'The stepping stands above the invoice\'s head.');
        $this->assertStringNotContainsString('mh-page-header__back', $html, 'Back is the page\'s one way back.');
        $this->assertStringNotContainsString('This invoice is no longer in the list.', $html);
    }

    public function test_an_invoice_worked_out_of_its_list_says_so(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice', ['state' => 'paid', 'owed' => M::money(0)]));
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice').'/neighbors', 200, ['etag' => '"r1e506f3e688e160b702937aaab4cc2ed"', 'previous' => null, 'next' => null, 'place' => null, 'totalSize' => 4, 'totalSizeIsMore' => false, 'inList' => false]);

        $this->get('/admin/invoices/'.A::id('invoice').'?from='.urlencode('/admin/invoices?state=open'))->assertSee('<span class="mh-steps__place" data-testid="place">No longer in this list.</span>', false);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function addressesNotTheList(): array
    {
        return [
            'none' => [''],
            'another site' => ['?from='.urlencode('https://elsewhere.example/admin/invoices?state=open')],
            'a path of another site' => ['?from='.urlencode('//elsewhere.example/admin/invoices')],
            'a page outside the admin screens' => ['?from='.urlencode('/portal/profile')],
        ];
    }

    public function test_opened_from_another_page_of_the_admin_screens_back_alone_leads_there_its_address_kept(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));
        $account = '/admin/people/'.A::id('payer').'/account';

        $this->withHeader('Referer', 'http://localhost'.$account.'?cursor=abc')->get('/admin/invoices/'.A::id('invoice'))
            ->assertRedirect('http://localhost/admin/invoices/'.A::id('invoice').'?from='.urlencode($account.'?cursor=abc'));
        $html = (string) $this->get('/admin/invoices/'.A::id('invoice').'?from='.urlencode($account.'?cursor=abc'))->assertOk()->getContent();

        $steps = self::between($html, 'data-testid="stepping"', '</nav>');
        $this->assertStringContainsString('href="'.$account.'?cursor=abc" title="Back to the page you came from" data-testid="back"', $steps);
        $this->assertStringNotContainsString('data-testid="previous"', $steps);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/invoices/'.A::id('invoice').'/neighbors'), 'Another page is no list, and nothing of it is read.');
    }

    #[DataProvider('addressesNotTheList')]
    public function test_opened_another_way_it_draws_back_alone_to_the_list_with_nothing_set(string $query): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));

        $html = (string) $this->get('/admin/invoices/'.A::id('invoice').$query)->assertOk()->getContent();

        $steps = self::between($html, 'data-testid="stepping"', '</nav>');
        $this->assertStringContainsString('aria-label="Back to Invoices"', $html);
        $this->assertStringContainsString('<a class="btn btn-outline-primary" href="http://localhost/admin/invoices" title="Back to Invoices" data-testid="back">', $steps);
        $this->assertStringNotContainsString('data-testid="previous"', $steps);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/invoices/'.A::id('invoice').'/neighbors'), 'An address that is not this list\'s is not read.');
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/people/'.A::id('invoice').'/neighbors'));
    }

    public function test_raising_an_invoice_names_the_person_sends_the_lines_typed_and_goes_on_to_the_invoice(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $form = $this->get('/admin/people/'.A::id('payer').'/invoices/new');
        self::assertAdminPage($form);
        $form->assertSeeInOrder(['Create an invoice for Sample Payer', 'Lines', 'Type', 'Description', 'Amount before tax, in USD', 'Remove', '+ Add line', 'Reason', 'Due on', 'Create the invoice']);
        $this->assertSame(0, substr_count((string) preg_replace('#<template data-mh-repeater-template>.*?</template>#s', '', (string) $form->getContent()), 'data-testid="raiseLine"'), 'No line to start.');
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
        $this->assertSame('Invoice created', session('admin.done'));
    }

    public function test_lines_left_after_a_remove_are_sent_in_order_and_with_script_off_add_line_sends_nothing(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/people/'.A::id('payer'), 200, A::person('payer', 'Sample Payer'));
        $lines = [0 => ['type' => 'fee', 'words' => 'Blade', 'amount' => '3'], 3 => ['type' => 'materialsFee', 'words' => 'Acrylic sheet', 'amount' => '12.5']];
        $form = ['lines' => $lines, 'reason' => 'Used in class.', 'dueOn' => '', 'currency' => 'USD', 'idempotencyKey' => str_repeat('b', 32)];

        $this->post('/admin/people/'.A::id('payer').'/invoices', [...$form, 'mhRepeater' => 'add lines'])->assertRedirect('http://localhost/admin/people/'.A::id('payer').'/invoices/new');

        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/invoices'), 'Add saves nothing.');
        $redrawn = (string) preg_replace('#<template data-mh-repeater-template>.*?</template>#s', '', (string) $this->get('/admin/people/'.A::id('payer').'/invoices/new')->assertOk()->getContent());
        $this->assertSame(3, substr_count($redrawn, 'data-testid="raiseLine"'), 'The lines typed, and one more.');
        $this->assertMatchesRegularExpression('/name="lines\[3\]\[words\]"\s+value="Acrylic sheet"/', $redrawn);
        $this->assertStringContainsString('id="raiseInvoice-lines-4-words"', $redrawn);

        $this->api->respond('POST', '/api/v1/invoices', 201, M::invoice('raised'));
        $this->post('/admin/people/'.A::id('payer').'/invoices', $form)->assertRedirect('http://localhost/admin/invoices/'.A::id('raised').'?from='.urlencode('/admin/people/'.A::id('payer').'/account'));

        $this->assertSame([['type' => 'fee', 'words' => 'Blade', 'amount' => ['amount' => 300, 'currency' => 'USD']], ['type' => 'materialsFee', 'words' => 'Acrylic sheet', 'amount' => ['amount' => 1250, 'currency' => 'USD']]],
            $this->api->callsTo('POST', '/api/v1/invoices')[0]['body']['lines'] ?? null);
    }

    public function test_an_invoice_due_today_sends_no_day(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('POST', '/api/v1/invoices', 201, M::invoice('raised'));

        $this->post('/admin/people/'.A::id('payer').'/invoices', ['lines' => [['type' => 'fee', 'words' => 'A replaced saw blade', 'amount' => '10']], 'reason' => 'A blade broken in use.', 'dueOn' => '', 'currency' => 'USD'])
            ->assertRedirect('http://localhost/admin/invoices/'.A::id('raised').'?from='.urlencode('/admin/people/'.A::id('payer').'/account'));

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
        $this->post('/admin/people/'.A::id('payer').'/invoices', ['reason' => 'x', 'currency' => 'USD'])->assertRedirect($form);
        $this->get($form)->assertSee('Nothing was sent. Correct the fields marked.')->assertSee('id="raiseInvoice-lines-error">Enter at least one line.</div>', false);
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/invoices'));

        $this->api->respond('POST', '/api/v1/invoices', 403, A::refusal('permissionMissing', 'Your role raises invoices for sessions only. Ask the treasurer.', permission: 'money.invoice.create'));
        $this->assertBackWithRefusal($this->post('/admin/people/'.A::id('payer').'/invoices', ['lines' => [['type' => 'fee', 'words' => 'Dues', 'amount' => '50']], 'reason' => 'x', 'currency' => 'USD']), $form,
            'Your role raises invoices for sessions only. Ask the treasurer.');
    }

    public function test_charging_the_saved_card_is_its_own_step_and_goes_on_to_the_charge_to_wait_for_it(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/invoices/'.A::id('invoice').'/pay';
        $from = '/admin/invoices/'.A::id('invoice');

        $again = $this->sendThroughReauthentication('POST', $path, 202, ['charge' => M::charge('charge', ['state' => 'ordered', 'settledAt' => null, 'paymentId' => null]), 'creditApplied' => M::money(0)], $from, 'POST', $from.'/charge',
            ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('b', 32), ChargeInvoice::SHOWN => '1800 USD'], 'payInvoiceWithSavedMethod', ['invoiceId' => A::id('invoice')]);

        $again->assertRedirect('http://localhost/admin/charges/'.A::id('charge').'?from='.rawurlencode('/admin/invoices/'.A::id('invoice')));
        $this->assertSame(str_repeat('b', 32), $this->api->callsTo('POST', $path)[1]['headers']['Idempotency-Key']);
        $this->assertSame('Charge started', session('admin.done'));
    }

    public function test_the_box_names_what_the_card_is_charged_once_the_credit_comes_off_and_sends_it_back(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice', ['creditApplied' => M::money(500), 'amountDue' => M::money(1000)]));

        $page = (string) $this->get('/admin/invoices/'.A::id('invoice'))->assertOk()->getContent();

        $this->assertStringContainsString('Charge $10.00 to Sample Payer', $page);
        $this->assertStringContainsString('data-testid="chargeCredit">$5.00 of Sample Payer', $page);
        $this->assertStringContainsString('name="'.ChargeInvoice::SHOWN.'" value="1000 USD"', $page);
    }

    public function test_an_invoice_the_credit_pays_in_full_is_paid_with_it_and_the_page_says_so(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice', ['creditApplied' => M::money(1500), 'amountDue' => M::money(0)]));
        $this->get('/admin/invoices/'.A::id('invoice'))->assertOk()->assertSee('Pay with their credit');
        $path = '/api/v1/invoices/'.A::id('invoice').'/pay';
        $this->api->respond('POST', $path, 202, ['charge' => null, 'creditApplied' => M::money(1500)]);

        $this->post('/admin/invoices/'.A::id('invoice').'/charge', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('b', 32), ChargeInvoice::SHOWN => '0 USD'])
            ->assertRedirect('http://localhost/admin/invoices/'.A::id('invoice'));
        $this->assertSame(ChargeInvoice::PAID_WITH_CREDIT, session('admin.done'));
        $this->assertSame(['expectedTotal' => ['amount' => 0, 'currency' => 'USD']], $this->api->callsTo('POST', $path)[0]['body']);
    }

    public function test_a_charge_a_role_may_not_make_is_refused_beside_its_box_in_the_apis_words(): void
    {
        $this->signInHolding(self::TREASURER);
        $path = '/api/v1/invoices/'.A::id('invoice').'/pay';
        $this->api->respond('POST', $path, 403, A::refusal('permissionMissing', 'Your role charges saved cards for membership only.', permission: 'money.invoice.pay'));
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));

        $this->from('/admin/invoices/'.A::id('invoice'))->post('/admin/invoices/'.A::id('invoice').'/charge', ['etag' => '"rTestTag"', 'idempotencyKey' => str_repeat('c', 32), ChargeInvoice::SHOWN => '1800 USD']);
        $page = $this->get('/admin/invoices/'.A::id('invoice'));

        $page->assertSee('Your role charges saved cards for membership only.');
        $box = self::between((string) $page->getContent(), 'id="chargeInvoice"', '</details>');
        $this->assertStringContainsString('data-mh-confirm-action-opens', $box, 'The box opens again, its refusal inside it.');
        $this->assertStringContainsString('Your role charges saved cards for membership only.', $box);
    }

    public function test_adjusting_a_line_sends_the_type_the_amount_in_minor_units_and_the_reason(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));
        $form = $this->get('/admin/invoices/'.A::id('invoice').'/lines/'.A::id('line').'/adjust');
        $form->assertSee('Adjust A replaced saw blade')->assertSee('It charges $15.00, and $15.00 is still owed.')->assertSeeInOrder(['Waive it', 'Void it', 'Amount, in USD', 'Reason', 'Adjust the line']);

        $path = '/api/v1/invoices/'.A::id('invoice').'/adjustments';
        $this->sendThroughReauthentication('POST', $path, 201, M::adjustment('adjustment', 'invoice', 'line', 'void', 1500), '/admin/invoices/'.A::id('invoice').'/lines/'.A::id('line').'/adjust', 'POST', '/admin/invoices/'.A::id('invoice').'/lines/'.A::id('line').'/adjustments',
            ['type' => 'void', 'amount' => '15', 'reason' => 'Charged twice.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('d', 32)], 'createInvoiceAdjustment', ['invoiceId' => A::id('invoice')]);

        $this->assertSame(['type' => 'void', 'lineId' => A::id('line'), 'amount' => ['amount' => 1500, 'currency' => 'USD'], 'reason' => 'Charged twice.'], $this->api->callsTo('POST', $path)[1]['body']);
        $this->assertSame('Amount voided', session('admin.done'));
    }

    public function test_an_adjustment_of_a_line_the_invoice_lacks_is_not_found_and_one_refused_is_in_the_apis_words(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));
        $this->get('/admin/invoices/'.A::id('invoice').'/lines/'.A::id('nothing').'/adjust')->assertNotFound();

        $this->api->respond('POST', '/api/v1/invoices/'.A::id('invoice').'/adjustments', 409, A::refusal('refundUnderWay', 'A refund of this line is under way. Adjust it once the refund is settled.'));
        $this->assertBackWithRefusal($this->post('/admin/invoices/'.A::id('invoice').'/lines/'.A::id('line').'/adjustments', ['type' => 'void', 'amount' => '1', 'reason' => 'x', 'currency' => 'USD']),
            '/admin/invoices/'.A::id('invoice').'/lines/'.A::id('line').'/adjust', 'A refund of this line is under way. Adjust it once the refund is settled.');
    }

    public function test_a_payment_made_outside_is_recorded_with_its_method_day_and_note(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));
        $form = $this->get('/admin/invoices/'.A::id('invoice').'/payment');
        $form->assertSeeInOrder(['Record a payment on invoice I-INVOIC', '$15.00 is owed', 'Cash', 'Check', 'Bank transfer', 'Amount, in USD', 'The day it was received', 'Note', 'Record the payment'])->assertSee('value="15.00"', false);

        $path = '/api/v1/invoices/'.A::id('invoice').'/payments';
        $this->sendThroughReauthentication('POST', $path, 201, M::payment('recorded', ['method' => 'check']), '/admin/invoices/'.A::id('invoice').'/payment', 'POST', '/admin/invoices/'.A::id('invoice').'/externalPayments',
            ['method' => 'check', 'amount' => '15.00', 'receivedOn' => '2030-01-14', 'note' => 'Check 1042.', 'currency' => 'USD', 'idempotencyKey' => str_repeat('e', 32)], 'recordExternalPayment', ['invoiceId' => A::id('invoice')]);

        $this->assertSame(['method' => 'check', 'amount' => ['amount' => 1500, 'currency' => 'USD'], 'receivedOn' => '2030-01-14', 'note' => 'Check 1042.'], $this->api->callsTo('POST', $path)[1]['body']);
        $this->assertSame('Payment recorded', session('admin.done'));
    }

    public function test_a_payment_with_no_method_or_day_is_marked_and_nothing_is_sent(): void
    {
        $this->signInHolding(self::TREASURER);
        $this->api->fallback('GET', '/api/v1/invoices/'.A::id('invoice'), 200, M::invoice('invoice'));

        $this->assertBackWithRefusal($this->post('/admin/invoices/'.A::id('invoice').'/externalPayments', ['amount' => '15', 'currency' => 'USD']), '/admin/invoices/'.A::id('invoice').'/payment',
            'Nothing was sent. Correct the fields marked.', 'externalPayment-receivedOn');
        $this->assertSame([], $this->api->callsTo('POST', '/api/v1/invoices/'.A::id('invoice').'/payments'));
    }

    /**
     * A saved view of the invoices' report, the caller's own.
     *
     * @param  string  $word  The word its id is made from.
     * @param  array<string, string>  $parameters  Its parameters, as the report takes them.
     * @return array<string, mixed>
     */
    private static function savedView(string $word, array $parameters): array
    {
        return [
            'id' => A::id($word),
            'etag' => '"r0c3cb848dcc14bf0a8246b7740719a95"', 'reportKey' => 'invoiceList', 'name' => 'Unpaid and late', 'groupBy' => null, 'parameters' => $parameters,
            'sort' => null, 'shared' => true, 'madeBy' => null, 'yours' => ['mayChange' => true, 'mayRemove' => true], 'createdAt' => A::MOMENT, 'updatedAt' => A::MOMENT,
        ];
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
