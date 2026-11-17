<?php

declare(strict_types=1);

namespace Plugins\PayPal;

use App\Contracts\Capabilities\PaymentCheckoutHosts;
use App\Contracts\Capabilities\PaymentPresentation;
use App\Contracts\Capabilities\PluginNonsense;

/**
 * PayPal's button and its card fields on the checkout page (docs/design.md PAY-1, PAY-2, SEC-18): the
 * page loads PayPal's JavaScript SDK with its buttons and card fields components under the REST app's
 * client id, at the one address PayPal's sandbox and live system share, with Pay Later and PayPal Credit turned off, and the plugin's own small script
 * (`checkout.js`) draws them and hands back what PayPal approved. A card is typed into PayPal's frames
 * alone, and the client secret never reaches the page.
 *
 * The instruction to save a method belongs to an order's payment source, so a checkout that charges is
 * two orders the plugin made at PayPal before the page is drawn: one with PayPal as its payment source,
 * which the button approves, and one with a card as its source, which the card fields attach the card to.
 * One that only saves is two setup tokens likewise. PayPal takes an order for the button with no way back
 * only where it saves nothing, so a checkout given no way back that saves draws the card fields alone. The
 * script is told the checkout's id, which is PayPal's id for the button's order or setup token where there
 * is one and the card's otherwise, and PayPal's id for each, and hands back the checkout's id and the id
 * PayPal approved, so a completion is made only of the checkout it was entered for.
 *
 * PayPal's script writes a style element and the first frame of the button and of each card field into
 * the page, each with the nonce it reads from the `data-csp-nonce` attribute of its own script tag, so the
 * presentation names that attribute. The page lets in PayPal's hosts as PayPal's guide to a page's policy
 * lists them for its SDK: every host under `paypal.com` and under `paypalobjects.com`, for scripts,
 * frames, calls, pictures and style sheets. That guide names no host for fonts.
 */
final class CheckoutFields
{
    /** PayPal's JavaScript SDK, which loads the button and the card fields. */
    public const string SDK = 'https://www.paypal.com/sdk/js';

    /** The SDK's components the page draws. */
    public const string COMPONENTS = 'buttons,card-fields';

    /**
     * The funding sources PayPal's script is told not to offer: Pay Later and PayPal Credit, PayPal's credit
     * offers, which are left off for dues and fees. PayPal documents the `disable-funding` parameter of its
     * script's address, a list separated by commas, and its values `paylater` and `credit`, in the
     * JavaScript SDK's script configuration.
     */
    public const string DISABLED_FUNDING = 'paylater,credit';

    /** The hosts PayPal's guide to a page's policy lists for its SDK. */
    public const array HOSTS = ['*.paypal.com', '*.paypalobjects.com'];

    /** The attribute PayPal's script reads the page's nonce from. */
    public const string NONCE_ATTRIBUTE = 'data-csp-nonce';

    /** What the way back of a checkout given none is kept as. */
    public const string WAY_BACK = 'fields';

    /**
     * The button and the card fields of a checkout, for the orders or the setup tokens PayPal made for it.
     *
     * @param  string  $type  `order` or `setup`.
     * @param  string  $checkout  The checkout's id, as its beginning answered it.
     * @param  ?string  $paypal  PayPal's id for the button's order or setup token; null where none was made.
     * @param  ?string  $card  PayPal's id for the card fields' order or setup token; null where none was made.
     * @param  string  $clientId  The REST app's client id, which is no secret.
     * @param  string  $currency  The checkout's currency.
     *
     * @throws PluginNonsense When the presentation is not of its shape, which it always is.
     */
    public static function presentation(string $type, string $checkout, ?string $paypal, ?string $card, string $clientId, string $currency): PaymentPresentation
    {
        // The components are written with their comma, as PayPal's guides write them.
        $script = self::SDK.'?client-id='.rawurlencode($clientId).'&components='.self::COMPONENTS.'&currency='.rawurlencode($currency).'&intent=capture&disable-funding='.self::DISABLED_FUNDING;
        $hosts = new PaymentCheckoutHosts(self::HOSTS, self::HOSTS, self::HOSTS, self::HOSTS, self::HOSTS);

        return PaymentPresentation::fields([$script], $hosts, [
            'type' => $type,
            'checkout' => $checkout,
            'paypal' => $paypal,
            'card' => $card,
        ], [], self::NONCE_ATTRIBUTE);
    }

    /**
     * The id PayPal approved, where what the script handed back names the checkout kept: its id as
     * `checkout`, and one of PayPal's ids for it as the order or the setup token PayPal approved; null
     * for any other entry.
     *
     * @param  string  $type  `order` or `setup`.
     * @param  string  $checkout  The checkout's id.
     * @param  list<string>  $ids  PayPal's ids for it.
     * @param  array<array-key, mixed>  $entry  What the script handed back.
     */
    public static function approvedIn(string $type, string $checkout, array $ids, array $entry): ?string
    {
        $approved = $entry[$type === 'order' ? 'orderId' : 'setupToken'] ?? null;

        return ($entry['checkout'] ?? null) === $checkout && is_string($approved) && in_array($approved, $ids, true) ? $approved : null;
    }
}
