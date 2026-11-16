<?php

declare(strict_types=1);

namespace App\Services\Checkout;

use App\ApiClient\ApiClient;
use App\ApiClient\CheckoutRedirectInput;
use App\ApiClient\CheckoutsPlugin;
use App\ApiClient\CheckoutsStarted;
use App\ApiClient\Omitted;
use App\ApiClient\PaymentPresentationType;
use App\ApiClient\Refusal;
use App\Contracts\RandomSource;
use App\Support\FrontendWiring;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\Request;

/**
 * What every paying page does around the operation that starts its checkout (decision 23 of the phase 2
 * plan): it picks the payment plugin to pay through, gives a plugin that sends the payer to its company's
 * own page the two fixed addresses they come back to, with a fresh value that names the checkout on the
 * way back, and keeps what the start answered in this browser's session, with where the person goes once
 * it is done, so the checkout page under `/checkout` takes it from there. The start itself is the paying
 * page's own operation: startCheckout, savePaymentMethod or replacePaymentMethod.
 */
final readonly class CheckoutStarts
{
    /** The fixed path a payment company's page sends the payer back to after going through with it. */
    public const string RETURN_PATH = '/checkout/return';

    /** The fixed path a payment company's page sends the payer back to after turning back. */
    public const string CANCEL_PATH = '/checkout/cancel';

    /** How many random bytes the value that names a checkout on the way back holds. */
    private const int STATE_BYTES = 24;

    /**
     * @param  CheckoutSessions  $checkouts  The checkouts this session started.
     * @param  RandomSource  $random  The value that names a checkout on the way back.
     * @param  FrontendWiring  $wiring  The frontend's own addresses.
     * @param  UrlGenerator  $urls  The checkout page's address.
     */
    public function __construct(
        private CheckoutSessions $checkouts,
        private RandomSource $random,
        private FrontendWiring $wiring,
        private UrlGenerator $urls,
    ) {}

    /**
     * The payment plugin to pay through: the one the form chose where it is on offer, and otherwise the
     * one offered first.
     *
     * @param  ApiClient  $api  The API.
     * @param  ?string  $chosen  The plugin's id the form sent; null where it sent none.
     * @param  bool  $savesMethod  Whether only a plugin that saves the method entered will do.
     * @return CheckoutsPlugin|Refusal|null The plugin; the refusal of the list; null where none is on offer.
     */
    public function plugin(ApiClient $api, ?string $chosen, bool $savesMethod = false): CheckoutsPlugin|Refusal|null
    {
        $plugins = $api->listPaymentPlugins();
        if ($plugins instanceof Refusal) {
            return $plugins;
        }
        $offered = array_values(array_filter($plugins->items, static fn (CheckoutsPlugin $plugin): bool => ! $savesMethod || $plugin->savesMethod));
        foreach ($offered as $plugin) {
            if ($plugin->id === $chosen) {
                return $plugin;
            }
        }

        return $offered[0] ?? null;
    }

    /**
     * The addresses a plugin that sends the payer to its company's own page brings them back to, with a
     * fresh value naming the checkout; nothing for a plugin that shows its fields here.
     *
     * @param  CheckoutsPlugin  $plugin  The plugin paid through.
     * @param  Request  $request  The request, whose address the frontend states as its own.
     */
    public function redirectFor(CheckoutsPlugin $plugin, Request $request): CheckoutRedirectInput|Omitted
    {
        if ($plugin->presents !== PaymentPresentationType::Redirect) {
            return Omitted::Field;
        }
        $origin = $this->wiring->addressToState($request->getSchemeAndHttpHost());

        return new CheckoutRedirectInput($origin.self::RETURN_PATH, $origin.self::CANCEL_PATH, rtrim(strtr(base64_encode($this->random->bytes(self::STATE_BYTES)), '+/', '-_'), '='));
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
