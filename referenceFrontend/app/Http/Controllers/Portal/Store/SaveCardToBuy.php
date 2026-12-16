<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Store;

use App\ApiClient\ApiClient;
use App\ApiClient\CheckoutsPlugin;
use App\ApiClient\CurrentToken;
use App\ApiClient\PaymentPluginUse;
use App\ApiClient\Refusal;
use App\ApiClient\SavePaymentMethodRequest;
use App\Enums\PageReason;
use App\Http\Controllers\Portal\Payments\PaymentForms;
use App\Services\Admin\FormOutcome;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\CheckoutWords;
use App\Services\Checkout\PaymentChoice;
use App\Services\Portal\PortalPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Portal\PortalRefusals;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/store/{itemId}/prices/{itemPriceId}/method-saves`: save a card, for a member with none
 * saved, before buying an item (docs/design.md POR-20, PAY-36, `savePaymentMethod`), by the path the
 * member's Billing page saves one: a checkout that charges nothing, at the plugin chosen of those offered
 * for recurring charges that save a method ({@see PaymentChoice}), on the checkout page, which comes back
 * to the page that buys the item, with the amount the giver chose, once it is done. Saving where none is saved asks no reauthentication. A refusal goes
 * back to that page in the API's words.
 */
#[RespondsWith(PageReason::Payment)]
final readonly class SaveCardToBuy
{
    /** The back link's words on the checkout page. */
    public const string BACK_LABEL = 'Back to the Store';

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
     * @param  Request  $request  The form, with its idempotency key and an amount the giver chose.
     * @param  string  $itemId  The item's id, from the path.
     * @param  string  $itemPriceId  The price's id, from the path.
     */
    public function __invoke(Request $request, string $itemId, string $itemPriceId): RedirectResponse
    {
        $chosen = ShowBuyItem::chosenAmount(FormInput::filled($request, ShowBuyItem::AMOUNT));
        $backTo = $this->urls->route('portal.store.buy', ['itemId' => $itemId, 'itemPriceId' => $itemPriceId] + ($chosen === null ? [] : [ShowBuyItem::AMOUNT => $chosen]), false);
        $token = $this->person->token();
        if (! $token instanceof CurrentToken) {
            return $this->outcome->refused($request, $token ?? PortalRefusals::unreadable(), 'readCurrentToken', ShowBuyItem::FORM, $backTo);
        }
        $plugin = $this->starts->plugin($this->api, $request, PaymentPluginUse::RecurringCharges, true);
        if (! $plugin instanceof CheckoutsPlugin) {
            return $this->outcome->refused($request, $plugin ?? CheckoutWords::noWayToPay(), 'listPaymentPlugins', ShowBuyItem::FORM, $backTo);
        }
        $key = PaymentForms::keyOf($request, $this->keys);
        $redirect = $this->starts->redirectFor($plugin, $request, $key);
        $started = $this->api->savePaymentMethod($token->person->id, new SavePaymentMethodRequest($plugin->id, $redirect), $key);
        if ($started instanceof Refusal) {
            return $this->outcome->refused($request, $started, 'savePaymentMethod', ShowBuyItem::FORM, $backTo, ['personId' => $token->person->id]);
        }

        return new RedirectResponse($this->starts->keep($started, $redirect, $backTo, self::BACK_LABEL), 303);
    }
}
