<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\ApiClient\ApiClient;
use App\ApiClient\CheckoutRedirectInput;
use App\ApiClient\CheckoutsPlugin;
use App\ApiClient\CheckoutsStarted;
use App\ApiClient\Omitted;
use App\ApiClient\PaymentPluginUse;
use App\ApiClient\Refusal;
use App\Support\FrontendWiring;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * What every paying page does around the operation that starts its checkout (decision 23 of the phase 2
 * plan): it picks the payment plugin to pay through, of those the server offers for what the checkout pays,
 * the one the person chose where more than one is offered ({@see PaymentChoice}), gives the plugin the two fixed addresses a payer sent
 * away comes back to, with a value that names the checkout on the way back, made from the press's
 * idempotency key under the frontend's own key, so a repeat of the press sends the same body and the
 * server's first answer still fits it, and keeps what the start answered in this browser's session, with
 * where the person goes once it is done, so the checkout page under `/checkout` takes it from there. Every
 * plugin is given the way back: one that sends the payer to its company's own page needs it, and one that
 * shows its fields here may need it too, since its company's script can send the whole page away. The
 * start itself is the paying page's own operation: startCheckout, savePaymentMethod or replacePaymentMethod.
 */
final readonly class CheckoutStarts
{
    /** The fixed path a payment company's page sends the payer back to after going through with it. */
    public const string RETURN_PATH = '/checkout/return';

    /** The fixed path a payment company's page sends the payer back to after turning back. */
    public const string CANCEL_PATH = '/checkout/cancel';

    /** What the value that names a checkout on the way back is made for, so it is like no other value made under the key. */
    private const string STATE_PURPOSE = 'checkoutReturnState:';

    /**
     * @param  CheckoutSessions  $checkouts  The checkouts this session started.
     * @param  FrontendWiring  $wiring  The frontend's own addresses, and its key the value naming a checkout is made under.
     * @param  UrlGenerator  $urls  The checkout page's address.
     */
    public function __construct(
        private CheckoutSessions $checkouts,
        private FrontendWiring $wiring,
        private UrlGenerator $urls,
    ) {}

    /**
     * The plugins offered for each use, read once for each, for a page that draws its forms' ways to pay
     * ({@see PaymentChoice}) or a press that starts a checkout.
     *
     * @param  ApiClient  $api  The API, as the page's caller reaches it.
     */
    public function offered(ApiClient $api): OfferedPlugins
    {
        return new OfferedPlugins($api);
    }

    /**
     * The payment plugin to pay through, of those the server offers for the checkout's use in that use's
     * order: the one the form chose, or the one offered where only one is and the form sent no choice. A
     * choice the use no longer offers is refused, and so is a press that names none while more than one is
     * offered, so no plugin the person did not see and choose is sent; the page is drawn again with what
     * is offered now.
     *
     * @param  ApiClient  $api  The API.
     * @param  Request  $request  The press, with the plugin chosen in the set of the checkout ({@see PaymentChoice::FIELD}).
     * @param  PaymentPluginUse|string  $use  The checkout's use, as the server gave it: an invoice's or a
     *                                        purchase's `checkoutUse`, or `recurringCharges` where it saves the method.
     * @param  bool  $savesMethod  Whether the checkout saves the method entered, so only a plugin that saves one will do.
     * @param  ?OfferedPlugins  $offered  The plugins the press already read for its choice ({@see checkChoice()}), so
     *                                    the same use is not read twice; null to read them here.
     * @return CheckoutsPlugin|Refusal|null The plugin; the refusal of the list, of a choice no longer
     *                                      offered, or of no choice where several are; null where none is
     *                                      on offer and none was chosen.
     */
    public function plugin(ApiClient $api, Request $request, PaymentPluginUse|string $use, bool $savesMethod = false, ?OfferedPlugins $offered = null): CheckoutsPlugin|Refusal|null
    {
        return self::chosen($offered ?? $this->offered($api), $request, $use, $savesMethod);
    }

    /**
     * Whether the choice a form that opens something before its checkout sent is one the server offers now,
     * asked before anything is opened, so nothing is opened, accepted or sent for a plugin no longer
     * offered, or for none chosen where several are. Each set is checked against the plugins offered for
     * the use the form drew it from ({@see PaymentChoice::USE_FIELD}); a form that drew no set, as for a seat
     * free to the person, is not checked. The plugins read are kept in `$offered`, so the start of the
     * checkout that follows reads the same use no second time ({@see plugin()}).
     *
     * @param  OfferedPlugins  $offered  The plugins offered, read once for each use of the press.
     * @param  Request  $request  The press.
     * @param  ?string  $key  The set of the checkout that will follow ({@see PaymentChoice::PAYS} or
     *                        {@see PaymentChoice::SAVES}); null for each set the form drew.
     * @return ?Refusal The refusal to draw the form again with; null where the press may go on.
     */
    public function checkChoice(OfferedPlugins $offered, Request $request, ?string $key = null): ?Refusal
    {
        $uses = $request->request->all()[PaymentChoice::USE_FIELD] ?? null;
        if (! is_array($uses)) {
            return null;
        }
        foreach ($key === null ? [PaymentChoice::PAYS, PaymentChoice::SAVES] : [$key] as $set) {
            $use = $uses[$set] ?? null;
            if (! is_string($use) || $use === '') {
                continue;
            }
            $chosen = self::chosen($offered, $request, PaymentPluginUse::tryFrom($use) ?? $use, $set === PaymentChoice::SAVES);
            if ($chosen instanceof Refusal) {
                return $chosen;
            }
        }

        return null;
    }

    /**
     * The plugin a press chose of those offered for a use, as {@see plugin()} says. A choice sent where the
     * use now offers none is refused as there being no way to pay.
     *
     * @param  OfferedPlugins  $offered  The plugins offered.
     * @param  Request  $request  The press.
     * @param  PaymentPluginUse|string  $use  The use.
     * @param  bool  $savesMethod  Whether only a plugin that saves the method entered will do.
     * @return CheckoutsPlugin|Refusal|null The plugin; a refusal; null where none is offered and none was chosen.
     */
    private static function chosen(OfferedPlugins $offered, Request $request, PaymentPluginUse|string $use, bool $savesMethod): CheckoutsPlugin|Refusal|null
    {
        $plugins = $offered->of($use, $savesMethod);
        if ($plugins instanceof Refusal) {
            return $plugins;
        }
        $sets = $request->request->all()[PaymentChoice::FIELD] ?? null;
        $sent = is_array($sets) ? ($sets[$savesMethod ? PaymentChoice::SAVES : PaymentChoice::PAYS] ?? null) : null;
        if (! is_string($sent) || $sent === '') {
            return count($plugins) > 1 ? CheckoutWords::notChosen() : ($plugins[0] ?? null);
        }
        foreach ($plugins as $plugin) {
            if ($plugin->id === $sent) {
                return $plugin;
            }
        }

        return $plugins === [] ? CheckoutWords::noWayToPay() : CheckoutWords::notOffered();
    }

    /**
     * The addresses a payer sent away comes back to, with a value naming the checkout: the keyed digest
     * of the press's idempotency key, which no one without the frontend's key can work out, and which a
     * repeat of the same press makes again. Every plugin is given them, whatever way it presents, and the
     * server refuses the start where the frontend's client does not hold the two addresses.
     *
     * @param  CheckoutsPlugin  $plugin  The plugin paid through, which is given them whatever way it presents.
     * @param  Request  $request  The request, whose address the frontend states as its own.
     * @param  string  $idempotencyKey  The key the press's start is sent under.
     */
    public function redirectFor(CheckoutsPlugin $plugin, Request $request, #[\SensitiveParameter] string $idempotencyKey): CheckoutRedirectInput
    {
        $origin = $this->wiring->addressToState($request->getSchemeAndHttpHost());

        return new CheckoutRedirectInput($origin.self::RETURN_PATH, $origin.self::CANCEL_PATH, rtrim(strtr(base64_encode(hash_hmac('sha256', self::STATE_PURPOSE.$idempotencyKey, $this->wiring->frontendKey(), true)), '+/', '-_'), '='));
    }

    /**
     * Keep a checkout just started, and give the address of its page.
     *
     * @param  CheckoutsStarted  $started  What the start answered, its secret among it.
     * @param  CheckoutRedirectInput|Omitted  $redirect  What the start was given for a company's own page.
     * @param  string  $backTo  The path on the frontend the person goes back to once it is done.
     * @param  string  $backLabel  What the link back says.
     * @param  ?string  $linkRecordId  The record of the pay link it was started from; null for none.
     */
    public function keep(#[\SensitiveParameter] CheckoutsStarted $started, CheckoutRedirectInput|Omitted $redirect, string $backTo, string $backLabel, ?string $linkRecordId = null): string
    {
        $this->checkouts->keep(new KeptCheckout(
            $started->checkout->id,
            $started->secret,
            $started->checkout->presentation,
            $redirect instanceof CheckoutRedirectInput ? $redirect->state : null,
            $backTo,
            $backLabel,
            $linkRecordId,
        ));

        return $this->urls->route('checkout.show', ['checkoutId' => $started->checkout->id], false);
    }
}
