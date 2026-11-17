<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Donations;

use App\ApiClient\ApiClient;
use App\ApiClient\CheckoutGuardState;
use App\ApiClient\CheckoutState;
use App\ApiClient\Purchase;
use App\ApiClient\PurchaseState;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\CheckoutWords;
use App\Services\Purchases\PurchaseSessions;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /donate/{purchaseId}`: the page after a donation's payment (docs/design.md PAY-18), drawn by where
 * the purchase stands as `readPurchase` answers it with the secret this browser's session keeps:
 *
 * - **Completed:** thanks, and that the receipt is on its way to their email.
 * - **Expired or canceled:** that nothing was charged, with the way to start again on Donate.
 * - **Unfulfilled:** the server's words.
 * - **Open:** as the joining's page: while the payment is still going through it says so; otherwise the
 *   gift, line by line with the total, and the one button that goes on to the checkout page
 *   ({@see PayForDonation}), or, while payments cannot be taken, what is so and no button.
 *
 * A purchase this session did not start, or one the server no longer has, is the page that says it
 * cannot be found here, with the way back to Donate.
 */
final readonly class ShowDonation
{
    /** The name of the page's form, as its refusal names it. */
    public const string FORM = 'donation';

    /** What the checkout page's way back says. */
    public const string BACK_LABEL = 'Back to your donation';

    /** What the page says while the payment is still going through. */
    public const string UNDER_WAY = 'Your payment is still going through. Open this page again in a moment.';

    /**
     * @param  ApiClient  $api  The API.
     * @param  PurchaseSessions  $purchases  The purchases this session started.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key the press sends once.
     * @param  Session  $session  What the last press left.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PurchaseSessions $purchases,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Session $session,
        private Factory $views,
    ) {}

    /**
     * The page of a donation.
     *
     * @param  UrlGenerator  $urls  The routes.
     * @param  string  $purchaseId  The purchase's id.
     */
    public static function page(UrlGenerator $urls, string $purchaseId): string
    {
        return $urls->route('donate.purchase', ['purchaseId' => $purchaseId], false);
    }

    /**
     * The page.
     *
     * @param  Request  $request  The request, for the key of a press refused.
     * @param  string  $purchaseId  The purchase's id.
     */
    public function __invoke(Request $request, string $purchaseId): Response
    {
        $kept = $this->purchases->find($purchaseId);
        $read = $kept === null ? null : $this->api->readPurchase($kept->id, $kept->secret);
        $shown = $read instanceof Refusal ? $this->refusals->forPerson($read, 'readPurchase') : null;
        if ($read === null || $shown?->knownCode() === RefusalCode::NotFound) {
            return new Response($this->views->make('public.donate.notHere')->render(), 404, ['Cache-Control' => 'no-store, private']);
        }
        $purchase = $read instanceof Purchase ? $read : null;
        $ready = $purchase !== null && $purchase->state === PurchaseState::Open && ! $purchase->paymentUnderWay;
        $guard = $ready ? $this->api->readCheckoutState() : null;

        return new Response($this->views->make('public.donate.purchase', [
            'purchase' => $purchase,
            'readRefusal' => $shown,
            'ready' => $ready,
            'guardWords' => match (true) {
                ! $guard instanceof CheckoutState => null,
                $guard->state === CheckoutGuardState::Paused => CheckoutWords::PAUSED,
                $guard->state === CheckoutGuardState::Challenged => CheckoutWords::CHALLENGED,
                default => null,
            },
            'guardRefusal' => $guard instanceof Refusal ? $this->refusals->forPerson($guard, 'readCheckoutState') : null,
            'faults' => FormFaults::fromSession($this->session),
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
