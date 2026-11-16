<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\ApiClient\ApiClient;
use App\ApiClient\CheckoutsPlugin;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\StartPurchaseCheckoutRequest;
use App\Services\Purchases\KeptPurchase;
use Illuminate\Http\Request;

/**
 * How a page starts the checkout of a purchase this browser's session keeps (docs/design.md PAY-2): it
 * picks the payment plugin, only one that saves the card where the purchase saves it, starts the checkout
 * with `startPurchaseCheckout` and the purchase's secret, and keeps it for the checkout page with the
 * page the person goes back to. Once the checkout page reads the checkout paid, it sends the browser
 * straight back there, so that page says what was bought; dropped, or refused, the checkout page offers
 * the same way back. A refusal is answered for the page to show in the API's words.
 */
final readonly class PurchaseCheckouts
{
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
     * @param  bool  $savesMethod  Whether the purchase saves the card entered, as it reads.
     * @param  string  $backTo  The path on the frontend of the purchase's own page.
     * @param  string  $backLabel  What the way back to it says.
     * @param  string  $idempotencyKey  The key the press is sent once under.
     * @return string|Refusal The checkout page's path; the refusal of the list of plugins, of none on
     *                        offer, or of the start.
     */
    public function start(ApiClient $api, Request $request, KeptPurchase $purchase, bool $savesMethod, string $backTo, string $backLabel, string $idempotencyKey): string|Refusal
    {
        $plugin = $this->starts->plugin($api, null, $savesMethod);
        if (! $plugin instanceof CheckoutsPlugin) {
            return $plugin ?? CheckoutWords::noWayToPay();
        }
        $redirect = $this->starts->redirectFor($plugin, $request, $idempotencyKey);
        $started = $api->startPurchaseCheckout($purchase->id, new StartPurchaseCheckoutRequest($purchase->secret, $plugin->id, Omitted::Field, $redirect), $idempotencyKey);
        if ($started instanceof Refusal) {
            return $started;
        }

        return $this->starts->keep($started, $redirect, $backTo, $backLabel);
    }
}
