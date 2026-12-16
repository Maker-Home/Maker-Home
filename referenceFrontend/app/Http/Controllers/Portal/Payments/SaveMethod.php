<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Payments;

use App\ApiClient\ApiClient;
use App\ApiClient\CheckoutsPlugin;
use App\ApiClient\CurrentToken;
use App\ApiClient\PaymentPluginUse;
use App\ApiClient\Refusal;
use App\ApiClient\ReplacePaymentMethodRequest;
use App\ApiClient\SavePaymentMethodRequest;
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
 * `POST /portal/payments/method-saves` and `POST /portal/payments/method-replacements`: save a card for
 * renewals, or put a new one in place of the one saved (docs/design.md POR-6, PAY-36, PAY-9). Each starts
 * a checkout that charges nothing, at the plugin chosen of those offered for recurring charges that save a
 * method, or the only one ({@see PaymentChoice}), and the browser goes
 * on to the checkout page, which comes back here once it is done. Saving where none is saved asks no
 * reauthentication (`savePaymentMethod`); replacing asks a recent one (`replacePaymentMethod`), asked as for any
 * portal form ({@see FormOutcome}), and the saved card stays until the new one is saved. The route says
 * which of the two the form is.
 */
#[RespondsWith(PageReason::Payment)]
final readonly class SaveMethod
{
    /** The route's default that marks the form that replaces the saved card. */
    public const string REPLACES = 'replaces';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose card it is.
     * @param  CheckoutStarts  $starts  The plugin, and the checkout kept for its page.
     * @param  FormOutcome  $outcome  Back to the Billing page with a refusal, or on to give a reauthentication.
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
     * Start the checkout that saves the card.
     *
     * @param  Request  $request  The form, whose route says whether it replaces.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('portal.payments', [], false);
        $replaces = $request->route()?->defaults[self::REPLACES] ?? false;
        $operation = $replaces === true ? 'replacePaymentMethod' : 'savePaymentMethod';
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', ShowPayments::METHOD_FORM, $backTo);
        }
        $plugin = $this->starts->plugin($this->api, $request, PaymentPluginUse::RecurringCharges, true);
        if (! $plugin instanceof CheckoutsPlugin) {
            return $this->outcome->refused($request, $plugin ?? CheckoutWords::noWayToPay(), 'listPaymentPlugins', ShowPayments::METHOD_FORM, $backTo);
        }
        $key = PaymentForms::keyOf($request, $this->keys);
        $redirect = $this->starts->redirectFor($plugin, $request, $key);
        $started = $replaces === true
            ? $this->api->replacePaymentMethod($token->person->id, new ReplacePaymentMethodRequest($plugin->id, $redirect), $key)
            : $this->api->savePaymentMethod($token->person->id, new SavePaymentMethodRequest($plugin->id, $redirect), $key);
        if ($started instanceof Refusal) {
            return $this->outcome->refused($request, $started, $operation, ShowPayments::METHOD_FORM, $backTo, ['personId' => $token->person->id]);
        }

        return new RedirectResponse($this->starts->keep($started, $redirect, $backTo, PaymentForms::BACK_LABEL), 303);
    }
}
