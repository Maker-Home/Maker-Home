<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\MoneyInput;
use App\ApiClient\Purchase;
use App\ApiClient\Refusal;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Checkout\OfferedPlugins;
use App\Services\Checkout\PurchaseCheckouts;
use App\Services\Purchases\KeptPurchase;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Payments\AmountShown;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /sessions/{sessionId}/purchases/{purchaseId}/checkouts`: "Pay" on the held step of the nonmember's
 * side of a session's panel (docs/design.md EVT-4, EVT-6, D222, `startPurchaseCheckout`). It starts the
 * checkout of the seats held, with the form's idempotency key so a second press starts one, and sends the
 * browser to the checkout page, where the card is typed and the charge is waited for. Once it is paid the
 * checkout page sends the browser back to the session's page, which says they are registered; where the
 * payment is dropped or turned back, its way back leads there too, and the seats stay held until their
 * time is up. Pay sends the total the side drew; where the server refuses it `priceChanged`, the side is
 * drawn again from a fresh read with the server's words. A refusal of the start goes back to the panel in
 * the server's words. Where this browser holds
 * no such purchase for the session, it goes back to the session's page.
 */
#[RespondsWith(PageReason::Payment)]
final readonly class PayForSessionPurchase
{
    /** What the checkout page's way back says. */
    public const string BACK_LABEL = 'Back to the session';

    /**
     * @param  ApiClient  $api  The API, with no person's token for a visitor and the member's own for a member.
     * @param  HeldPurchases  $held  The purchase's secret.
     * @param  PurchaseCheckouts  $checkouts  The start of its checkout.
     * @param  FormOutcome  $outcome  Back to the session's page with a refusal.
     * @param  UrlGenerator  $urls  The session's page.
     */
    public function __construct(
        private ApiClient $api,
        private HeldPurchases $held,
        private PurchaseCheckouts $checkouts,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Start the checkout.
     *
     * @param  Request  $request  The press: its idempotency key.
     * @param  string  $sessionId  The session's id, from the path.
     * @param  string  $purchaseId  The purchase's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId, string $purchaseId): RedirectResponse
    {
        $backTo = $this->urls->route('sessions.show', ['sessionId' => $sessionId], false);
        $secret = $this->held->secretOf($sessionId, $purchaseId);
        if ($secret === null) {
            return new RedirectResponse($backTo, 303);
        }
        $form = FormInput::text($request, 'side') === MemberSide::REGISTER_FORM ? MemberSide::REGISTER_FORM : NonmemberSide::HELD_FORM;
        // The total the side drew, sent as it is: the server begins the checkout for it or refuses it. A form
        // that carries none is drawn again from a fresh read, and nothing is called.
        $shown = AmountShown::sent(FormInput::filled($request, PurchaseCheckouts::SHOWN));
        if ($shown === null) {
            return new RedirectResponse($backTo, 303);
        }
        $started = $this->pay($request, $purchaseId, $secret, $shown, $backTo, FormInput::text($request, IdempotencyKeys::FIELD));

        return is_string($started)
            ? new RedirectResponse($started, 303)
            : $this->outcome->refused($request, $started, 'startPurchaseCheckout', $form, $backTo);
    }

    /**
     * Start the checkout of a purchase held for a session, which comes back to the session's page.
     *
     * @param  Request  $request  The press.
     * @param  string  $purchaseId  The purchase.
     * @param  string  $secret  Its secret.
     * @param  MoneyInput  $shown  The total the side drew, or that the answer opening the purchase gave.
     * @param  string  $backTo  The session's page.
     * @param  string  $key  The press's idempotency key.
     * @param  ?OfferedPlugins  $offered  The plugins the press read before it opened the purchase; null to read them here.
     * @return string|Refusal The checkout page's path; the refusal of reading the purchase or of the start.
     */
    public function pay(Request $request, string $purchaseId, #[\SensitiveParameter] string $secret, MoneyInput $shown, string $backTo, string $key, ?OfferedPlugins $offered = null): string|Refusal
    {
        $purchase = $this->api->readPurchase($purchaseId, $secret);
        if (! $purchase instanceof Purchase) {
            return $purchase;
        }

        return $this->checkouts->start($this->api, $request, new KeptPurchase($purchaseId, $secret, false), $shown, $purchase, $backTo, self::BACK_LABEL, $key, $offered);
    }
}
