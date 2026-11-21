<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\ApiClient\ApiClient;
use App\ApiClient\CheckoutsPlugin;
use App\ApiClient\MoneyInput;
use App\ApiClient\Omitted;
use App\ApiClient\Purchase;
use App\ApiClient\Refusal;
use App\ApiClient\StartPurchaseCheckoutRequest;
use App\Services\Purchases\KeptPurchase;
use App\Support\Payments\AmountShown;
use Illuminate\Http\Request;

/**
 * How a page starts the checkout of a purchase this browser's session keeps (docs/design.md PAY-2, PAY-4): it
 * picks the payment plugin of those offered for the purchase's `checkoutUse`, the one the form chose where it
 * drew a choice ({@see PaymentChoice}), only one that saves the card where the purchase saves it, starts the checkout
 * with `startPurchaseCheckout` and the purchase's secret, and keeps it for the checkout page with the
 * page the person goes back to. Once the checkout page reads the checkout paid, it sends the browser
 * straight back there, so that page says what was bought; dropped, or refused, the checkout page offers
 * the same way back. A refusal is answered for the page to show in the API's words. The start sends the
 * total the page drew from the server, as it is ({@see AmountShown}): the server begins
 * the checkout for that total or refuses it `priceChanged`, and the page is then drawn again from a fresh read.
 * Where the press carries the answer to the check public checkout asks, the start sends it
 * ({@see ChallengePages::answer()}); a wrong or missing one is refused, and the page draws a fresh check.
 */
final readonly class PurchaseCheckouts
{
    /** The field of a form that pays a purchase that carries back the total its page drew ({@see AmountShown}). */
    public const string SHOWN = 'shownTotal';

    /**
     * @param  CheckoutStarts  $starts  The plugin, the addresses of a company's own page, and the kept checkout.
     */
    public function __construct(private CheckoutStarts $starts) {}

    /**
     * Start the checkout of a purchase.
     *
     * @param  ApiClient  $api  The API, as the page's caller reaches it.
     * @param  Request  $request  The press, whose address the frontend states as its own.
     * @param  KeptPurchase  $purchase  The purchase, with its secret.
     * @param  MoneyInput  $shown  The total the page drew: the purchase read's, or the answer's that opened it.
     * @param  Purchase  $read  The purchase as it was read: whether it saves the card entered, and its checkout's use.
     * @param  string  $backTo  The path on the frontend of the purchase's own page.
     * @param  string  $backLabel  What the way back to it says.
     * @param  string  $idempotencyKey  The key the press is sent once under.
     * @param  ?OfferedPlugins  $offered  The plugins the press read before it opened the purchase
     *                                    ({@see CheckoutStarts::checkChoice()}); null to read them here.
     * @return string|Refusal The checkout page's path; the refusal of the list of plugins, of none on
     *                        offer, of a choice no longer offered or of none, or of the start.
     */
    public function start(ApiClient $api, Request $request, KeptPurchase $purchase, MoneyInput $shown, Purchase $read, string $backTo, string $backLabel, string $idempotencyKey, ?OfferedPlugins $offered = null): string|Refusal
    {
        $plugin = $this->starts->plugin($api, $request, $read->checkoutUse, $read->savesMethod, $offered);
        if (! $plugin instanceof CheckoutsPlugin) {
            return $plugin ?? CheckoutWords::noWayToPay();
        }
        $redirect = $this->starts->redirectFor($plugin, $request, $idempotencyKey);
        $started = $api->startPurchaseCheckout($purchase->id, new StartPurchaseCheckoutRequest($purchase->secret, $plugin->id, $shown, Omitted::Field, $redirect, ChallengePages::answer($request)), $idempotencyKey);
        if ($started instanceof Refusal) {
            return $started;
        }

        return $this->starts->keep($started, $redirect, $backTo, $backLabel);
    }
}
