<?php

declare(strict_types=1);

namespace Tests\Feature\Portal;

use App\Http\Controllers\Portal\Payments\PaymentForms;
use App\Http\Controllers\Portal\Payments\PayWithSavedMethod;
use Tests\Feature\Checkout\CheckoutTestCase;
use Tests\Support\Admin\ContractAnswers as A;
use Tests\Support\Admin\MoneyAnswers as M;
use Tests\Support\CreditAnswers;
use Tests\Support\IncludedPages;

/**
 * The member's own invoice page under Billing, with the client faked: the invoice document under a head that pays it
 * and prints it, the member's own invoice only, a refusal of a form that pays it drawn there, and the printed sheet
 * (PAY-13, POR-6).
 */
final class InvoicePageTest extends CheckoutTestCase
{
    /**
     * The page's address.
     */
    private static function page(): string
    {
        return '/portal/payments/invoices/'.A::id('invoice');
    }

    /**
     * An invoice of the member's, owed on, as the ledger gives it to them read alone.
     *
     * @return array<string, mixed>
     */
    private function invoice(): array
    {
        return CreditAnswers::off(M::money(1500), M::invoice('invoice', ['payer' => A::personSummary('signedIn', 'Sample Member'), 'reason' => null]));
    }

    /**
     * Script the account's read, with a saved card.
     */
    private function scriptAccount(): void
    {
        $person = '/api/v1/people/'.$this->personId;
        $this->api->respond('GET', $person.'/account', 200, IncludedPages::fold(['personId' => $this->personId, 'etag' => '"rd528b4dfdd572742dd755cb7f4403be3"', 'legacySubscriptions' => [], 'billingDay' => null, 'nextCharge' => null,
            'owed' => M::money(1500), 'overdue' => M::money(0), 'inCredit' => M::money(0), 'savedMethod' => null, 'things' => []], ['things', 'legacySubscriptions']));
        $this->api->respond('GET', $person.'/paymentMethods', 200, A::list([['id' => A::id('method'), 'etag' => '"ra5b2c7d17d467cda89ee16d5783053f9"', 'personId' => $this->personId, 'plugin' => ['id' => $this->pluginId, 'etag' => '"rd095e994a94df5b001680c1cf0f7f863"', 'name' => 'samplePay'],
            'type' => 'card', 'brand' => 'Visa', 'lastFour' => '4242', 'expiryMonth' => 8, 'expiryYear' => 2099, 'savedAt' => A::MOMENT, 'expiresBeforeNextRenewal' => false]]));
        $this->api->respond('GET', '/api/v1/paymentPlugins', 200, $this->plugins());
    }

    public function test_the_member_sees_their_invoice_as_a_document_under_a_head_that_pays_and_prints_it(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, $this->invoice());
        $this->scriptAccount();

        $page = $this->get(self::page());

        self::assertPortalPage($page);
        $page->assertSeeInOrder(['href="'.url('/portal/payments').'"', 'Billing', '<h1 class="page-title">Invoice I-INVOIC</h1>', 'data-testid="invoiceState">Unpaid</span>',
            'data-mh-invoice-print hidden data-testid="invoicePrint">Print</button>', 'data-testid="payWithSavedMethodForm"', 'name="'.PaymentForms::FROM_INVOICE.'" value="1"', 'Pay $15.00 with your saved card', 'data-testid="payWithNewCardForm"',
            'data-testid="invoiceDocument"', 'data-testid="invoiceBillTo">Sample Member</p>', 'A replaced saw blade', 'data-testid="invoiceClosing">$15.00</dd>', 'data-testid="invoiceNoPayments">None yet.</p>'], false);
        $page->assertDontSee('data-testid="adjustLine"', false);
        $this->assertCount(1, $this->api->callsTo('GET', '/api/v1/invoices/'.A::id('invoice')), 'The invoice is read once, and says what the saved card is charged.');
        $this->assertSame([['include' => 'paymentMethods']], array_column($this->api->callsTo('GET', '/api/v1/people/'.$this->personId.'/account'), 'query'), 'The account is read for the saved card alone.');
    }

    public function test_an_adult_of_the_payers_household_reads_the_invoice_and_is_offered_nothing_to_pay(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, CreditAnswers::off(M::money(1500), M::invoice('invoice')));
        $this->scriptAccount();

        $page = $this->get(self::page());

        $page->assertOk()->assertSee('data-testid="invoiceDocument"', false)->assertSee('data-testid="invoicePrint"', false)
            ->assertDontSee('data-testid="payWithSavedMethodForm"', false)->assertDontSee('data-testid="payWithNewCardForm"', false);
        $this->assertSame([], $this->api->callsTo('GET', '/api/v1/paymentPlugins'), 'No way to pay is read for a form not drawn.');
    }

    public function test_an_invoice_the_api_does_not_give_the_member_is_refused_and_draws_no_document(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 404, A::refusal('notFound', 'There is no such invoice.'));
        $this->scriptAccount();

        $page = $this->get(self::page());

        $page->assertNotFound()->assertSee('There is no such invoice.')->assertDontSee('data-testid="invoiceDocument"', false);
    }

    public function test_a_refused_payment_sent_from_the_invoice_comes_back_to_it_with_the_refusal_above_the_document(): void
    {
        $this->signInAsMember();
        $this->api->respond('POST', '/api/v1/invoices/'.A::id('invoice').'/pay', 409, A::refusal('nothingOwed', 'This invoice is paid in full.'));

        $this->post(self::page().'/saved-method-charges', ['etag' => '"rTestTag"', PayWithSavedMethod::SHOWN => '1500 USD', PaymentForms::FROM_INVOICE => '1'])->assertRedirect(self::page());
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, $this->invoice());
        $this->scriptAccount();

        $this->get(self::page())->assertSeeInOrder(['This invoice is paid in full.', 'data-testid="invoiceDocument"'], false);
    }

    public function test_the_printed_sheet_is_the_document_alone_black_on_white_on_letter(): void
    {
        $this->signInAsMember();
        $this->api->respond('GET', '/api/v1/invoices/'.A::id('invoice'), 200, $this->invoice());
        $this->scriptAccount();

        $page = $this->get(self::page());

        $page->assertSee('<link rel="stylesheet" href="/assets/invoice.css?v=', false)->assertSee('<script src="/assets/invoice.js?v=', false)->assertSee('<title>Invoice I-INVOIC', false);
        $print = (string) file_get_contents(public_path('assets/invoice.css'));
        $print = substr($print, (int) strpos($print, '@media print'));
        $this->assertStringContainsString("size: letter;\n        margin: 0.75in;", $print);
        $hiddenOnPaper = substr($print, 0, (int) strpos($print, 'display: none !important;'));
        foreach (['body > :not(.mh-shell)', '.mh-header', '.mh-shell__body > :not(.mh-shell__main)', '.mh-page-header', '.mh-record-head', '.mh-invoice-screen', '.mh-invoice .mh-invoice__act'] as $hidden) {
            $this->assertStringContainsString($hidden, $hiddenOnPaper, $hidden.' is not printed.');
        }
        $this->assertStringContainsString('color: #000 !important;', $print, 'The sheet is black on white.');
        $this->assertStringContainsString('break-inside: avoid;', $print, 'A line, the totals and the payments are kept whole.');
    }
}
