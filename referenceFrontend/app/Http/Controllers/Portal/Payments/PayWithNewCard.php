<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\CheckoutsPlugin;
use App\ApiClient\CurrentToken;
use App\ApiClient\LedgerInvoice;
use App\ApiClient\Omitted;
use App\ApiClient\PaymentPluginUse;
use App\ApiClient\Refusal;
use App\ApiClient\StartCheckoutRequest;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\CheckoutWords;
use App\Services\Checkout\PaymentChoice;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/payments/invoices/{invoiceId}/checkouts`: pay one of the member's own invoices with a
 * card typed into the payment company's fields (docs/design.md POR-6, PAY-2, PAY-4, `startCheckout`). The
 * checkout starts at the plugin chosen of those offered for the invoice's `checkoutUse`, read again here, or
 * for recurring charges where the card is saved ({@see PaymentChoice}), the browser goes on to the checkout
 * page, and that page comes back here once it is done; a refusal, and the checkout's way back, lead to the page the
 * form was on, the Billing page or the invoice's own. The form offers to save the card only to a member
 * with none saved, as the operation allows: the `saveMethod` box. A signed-in member paying their own invoice is neither asked
 * a check nor paused.
 */
#[RespondsWith(PageReason::Payment)]
final readonly class PayWithNewCard
{
    /** The form's box that saves the card entered. */
    public const string SAVE_FIELD = 'saveMethod';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Who is paying.
     * @param  CheckoutStarts  $starts  The plugin, and the checkout kept for its page.
     * @param  FormOutcome  $outcome  Back to the Billing page with a refusal.
     * @param  IdempotencyKeys  $keys  A fresh key, where the form sent none.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private CheckoutStarts $starts,
        private FormOutcome $outcome,
        private IdempotencyKeys $keys,
        private UrlGenerator $urls,
    ) {}

    /**
     * Start the checkout.
     *
     * @param  Request  $request  The form.
     * @param  string  $invoiceId  The invoice's id.
     */
    public function __invoke(Request $request, string $invoiceId): RedirectResponse
    {
        $backTo = PaymentForms::backTo($request, $this->urls, $invoiceId);
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', ShowPayments::newCardPayForm($invoiceId), $backTo);
        }
        $save = $request->request->get(self::SAVE_FIELD) === '1';
        $use = PaymentPluginUse::RecurringCharges;
        if (! $save) {
            $invoice = $this->api->readInvoice($invoiceId);
            if (! $invoice instanceof LedgerInvoice) {
                return $this->outcome->refused($request, $invoice, 'readInvoice', ShowPayments::newCardPayForm($invoiceId), $backTo);
            }
            $use = $invoice->checkoutUse;
        }
        $plugin = $this->starts->plugin($this->api, $request, $use, $save);
        if (! $plugin instanceof CheckoutsPlugin) {
            return $this->outcome->refused($request, $plugin ?? CheckoutWords::noWayToPay(), 'listPaymentPlugins', ShowPayments::newCardPayForm($invoiceId), $backTo);
        }
        $key = PaymentForms::keyOf($request, $this->keys);
        $redirect = $this->starts->redirectFor($plugin, $request, $key);
        $started = $this->api->startCheckout(new StartCheckoutRequest([$invoiceId], $plugin->id, $save ? true : Omitted::Field, $redirect), $key);
        if ($started instanceof Refusal) {
            return $this->outcome->refused($request, $started, 'startCheckout', ShowPayments::newCardPayForm($invoiceId), $backTo);
        }

        return new RedirectResponse($this->starts->keep($started, $redirect, $backTo, PaymentForms::fromInvoice($request) ? PaymentForms::BACK_TO_INVOICE : PaymentForms::BACK_LABEL), 303);
    }
}
