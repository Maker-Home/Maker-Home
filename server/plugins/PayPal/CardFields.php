<?php

declare(strict_types=1);

namespace Plugins\PayPal;

use App\Contracts\Capabilities\PaymentCheckoutHosts;
use App\Contracts\Capabilities\PaymentPresentation;
use App\Contracts\Capabilities\PluginNonsense;

/**
 * PayPal's own card fields on the checkout page, as its guides to advanced card payments and to saving a
 * card with and without a purchase give them (docs/design.md PAY-1, PAY-2, SEC-18): the page loads
 * PayPal's JavaScript SDK with its card fields component under the REST app's client id, which PayPal's
 * sandbox and live system share one address for, and the plugin's own small script (`checkout.js`)
 * draws the fields and hands back what they gave. The card is typed into PayPal's frames alone.
 *
 * A checkout that charges is an order the plugin made at PayPal before the page is drawn; the fields
 * attach the card to it, and the plugin then captures it. One that only saves is a setup token made
 * likewise; the fields attach the card to it, and the plugin then keeps it in the vault. Either way the
 * script is told PayPal's id for it, and hands that id back, so a completion is made only of the checkout
 * it was entered for.
 *
 * The page lets in PayPal's hosts as PayPal's guide to a page's policy lists them for its SDK: every
 * host under `paypal.com` and under `paypalobjects.com`, for scripts, frames, calls, pictures and style
 * sheets. That guide names no host for fonts.
 */
final class CardFields
{
    /** PayPal's JavaScript SDK, which loads the card fields. */
    public const string SDK = 'https://www.paypal.com/sdk/js';

    /** The hosts PayPal's guide to a page's policy lists for its SDK. */
    public const array HOSTS = ['*.paypal.com', '*.paypalobjects.com'];

    /** What the way back of a checkout on the card fields is kept as, since it has none. */
    public const string WAY_BACK = 'fields';

    /**
     * The card fields of a checkout, for the order or the setup token PayPal made for it.
     *
     * @param  string  $type  `order` or `setup`.
     * @param  string  $id  PayPal's id for it.
     * @param  string  $clientId  The REST app's client id, which is no secret.
     * @param  string  $currency  The checkout's currency.
     *
     * @throws PluginNonsense When the presentation is not of its shape, which it always is.
     */
    public static function presentation(string $type, string $id, string $clientId, string $currency): PaymentPresentation
    {
        $query = ['components' => 'card-fields', 'client-id' => $clientId];
        if ($type === 'order') {
            $query += ['currency' => $currency, 'intent' => 'capture'];
        }
        $hosts = new PaymentCheckoutHosts(self::HOSTS, self::HOSTS, self::HOSTS, self::HOSTS, self::HOSTS);

        return PaymentPresentation::fields([self::SDK.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986)], $hosts, [
            'type' => $type,
            'checkout' => $id,
        ]);
    }

    /**
     * Whether what the card fields gave names the checkout kept: its id as `checkout`, and again as the
     * order or the setup token PayPal's fields answered with.
     *
     * @param  string  $type  `order` or `setup`.
     * @param  string  $id  PayPal's id for it.
     * @param  array<array-key, mixed>  $entry  What the script handed back.
     */
    public static function enteredFor(string $type, string $id, array $entry): bool
    {
        $answered = $entry[$type === 'order' ? 'orderId' : 'setupToken'] ?? null;

        return ($entry['checkout'] ?? null) === $id && $answered === $id;
    }
}
