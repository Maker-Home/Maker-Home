<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Services;

use App\ApiClient\ApiClient;
use App\ApiClient\CheckoutsPlugin;
use App\ApiClient\CurrentToken;
use App\ApiClient\Refusal;
use App\ApiClient\SavePaymentMethodRequest;
use App\Http\Controllers\Portal\Payments\PaymentForms;
use App\Services\Admin\FormOutcome;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\CheckoutWords;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/services/{serviceId}/terms/{serviceTermId}/methodSaves`: save a card, for a member with
 * none saved, before taking a service (docs/design.md POR-6, PAY-36, `savePaymentMethod`), by the path the
 * member's Payments page saves one: a checkout that charges nothing, at the plugin offered first that
 * saves a method, on the checkout page, which comes back to the page that takes the service once it is
 * done. Saving where none is saved asks no reauthentication. A refusal goes back to that page in the
 * API's words.
 */
final readonly class SaveCardForService
{
    /** The back link's words on the checkout page. */
    public const string BACK_LABEL = 'Back to the service';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PortalPerson  $person  Whose card it is.
     * @param  CheckoutStarts  $starts  The plugin, and the checkout kept for its page.
     * @param  FormOutcome  $outcome  Back with a refusal.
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
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $serviceId  The service's id, from the path.
     * @param  string  $serviceTermId  The term's id, from the path.
     */
    public function __invoke(Request $request, string $serviceId, string $serviceTermId): RedirectResponse
    {
        $backTo = $this->urls->route('portal.services.take', ['serviceId' => $serviceId, 'serviceTermId' => $serviceTermId], false);
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', ShowTakeService::FORM, $backTo);
        }
        $plugin = $this->starts->plugin($this->api, null, true);
        if (! $plugin instanceof CheckoutsPlugin) {
            return $this->outcome->refused($request, $plugin ?? CheckoutWords::noWayToPay(), 'listPaymentPlugins', ShowTakeService::FORM, $backTo);
        }
        $key = PaymentForms::keyOf($request, $this->keys);
        $redirect = $this->starts->redirectFor($plugin, $request, $key);
        $started = $this->api->savePaymentMethod($token->personId, new SavePaymentMethodRequest($plugin->id, $redirect), $key);
        if ($started instanceof Refusal) {
            return $this->outcome->refused($request, $started, 'savePaymentMethod', ShowTakeService::FORM, $backTo, ['personId' => $token->personId]);
        }

        return new RedirectResponse($this->starts->keep($started, $redirect, $backTo, self::BACK_LABEL), 303);
    }
}
