<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Payments;

use App\ApiClient\AccountInclude;
use App\ApiClient\ApiClient;
use App\ApiClient\ApiPool;
use App\ApiClient\CurrentToken;
use App\ApiClient\LedgerInvoice;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\PaymentChoice;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /portal/payments/invoices/{invoiceId}`: one of the member's own invoices, laid out as a traditional
 * invoice, which prints as one (docs/design.md PAY-13, POR-6, `readInvoice`). The server gives an invoice to
 * its payer and the adults of the payer's household, and refuses anyone else, whose page says so. While it
 * is owed on, the head offers its payer, and no one else, the forms that pay it, the same as the Billing page's To pay card
 * (portal.payments.payForms): Pay with your saved card where a card is saved, naming what the card is charged
 * once the member's credit comes off, as the invoice's read says, or Pay with your credit where the credit pays
 * it all; and Pay with a new card, with the ways to pay offered for its `checkoutUse`. Those forms carry back
 * that they were sent from here, so a refusal is drawn here, above the document. The invoice and the account's
 * saved card are read together; the ways to pay follow the invoice, and are read only while it is owed on.
 */
final readonly class ShowInvoice
{
    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  ApiClient  $api  The API, for the ways to pay offered.
     * @param  PortalPerson  $person  Whose invoice this is.
     * @param  PortalResponses  $responses  The page when the API refuses.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key each form sends once.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     * @param  CheckoutStarts  $starts  The ways to pay Pay with a new card offers.
     */
    public function __construct(
        private ApiPool $pool,
        private ApiClient $api,
        private PortalPerson $person,
        private PortalResponses $responses,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
        private CheckoutStarts $starts,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the keys of a form refused.
     * @param  string  $invoiceId  The invoice's id, from the path.
     */
    public function __invoke(Request $request, string $invoiceId): Response
    {
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->responses->refusedPage($token ?? PortalRefusals::unreadable(), 'readCurrentToken', ShowPayments::TITLE);
        }
        $askedInvoice = $this->pool->readInvoice($invoiceId);
        $askedAccount = $this->pool->readAccount($token->person->id, AccountInclude::PaymentMethods->value);
        $invoice = $askedInvoice->answer();
        if ($invoice instanceof Refusal) {
            return $this->responses->refusedPage($invoice, 'readInvoice', 'Invoice');
        }
        $account = $askedAccount->answer();
        $methods = $account instanceof Refusal ? $account : ($account->included->paymentMethods ?? PortalRefusals::unreadable());
        $method = $methods instanceof Refusal ? null : ($methods->items[0] ?? null);
        // The forms that pay it are drawn for its payer alone, as Billing draws them: an adult of the payer's household reads it and pays nothing of it.
        $owed = ShowPayments::owedOn($invoice) && $invoice->payer->id === $token->person->id;

        return new Response($this->views->make('portal.payments.invoice', [
            'invoice' => $invoice,
            'owed' => $owed,
            'method' => $method,
            'methodsRefused' => $methods instanceof Refusal ? $this->refusals->forPerson($methods, 'readAccount') : null,
            // The invoice read alone says what of the member's credit comes off paying it with the saved card (PAY-32).
            'read' => $invoice->amountDue !== null && $invoice->creditApplied !== null ? $invoice : null,
            'keys' => ['savedMethod' => $this->keys->forForm($request, ShowPayments::savedMethodPayForm($invoiceId)), 'newCard' => $this->keys->forForm($request, ShowPayments::newCardPayForm($invoiceId))],
            'payChoice' => $owed ? $this->payChoice($invoice, ! $methods instanceof Refusal && $method === null) : PaymentChoice::none(),
            'faults' => FormFaults::fromSession($this->session),
        ])->render());
    }

    /**
     * The ways to pay of Pay with a new card: those offered for the invoice's `checkoutUse`, and, where the
     * form offers to save the card, those offered for recurring charges that save, shown while its box is ticked.
     *
     * @param  LedgerInvoice  $invoice  The invoice.
     * @param  bool  $offersSave  Whether the form offers to save the card: no card is saved, as the read says.
     */
    private function payChoice(LedgerInvoice $invoice, bool $offersSave): PaymentChoice
    {
        $offered = $this->starts->offered($this->api);

        return $offersSave ? $offered->choiceWithSave($invoice->checkoutUse, PayWithNewCard::SAVE_FIELD) : $offered->choice($invoice->checkoutUse);
    }
}
