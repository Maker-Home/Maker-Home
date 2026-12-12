<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Purchases;

use App\Enums\Payments\PaymentPluginUse;
use App\Http\Requests\Purchases\StartPurchaseCheckoutRequest;
use App\Http\Resources\Checkouts\CheckoutsStarted;
use App\Models\Purchases\Purchase;
use App\Services\Checkouts\PaymentPluginOffers;
use App\Services\Purchases\PurchaseCallers;
use App\Services\Purchases\PurchaseCheckouts;
use App\Services\Purchases\Purchases;
use App\Support\Refusal;

/**
 * Start a checkout of a purchase through a payment plugin (docs/design.md PAY-2, PAY-24, SEC-12): the page
 * that pays a purchase calls it once every required agreement is signed, and from there on pays it as it
 * pays invoices, with completeCheckout, readCheckout and retryCheckout. The checkout is for the purchase's
 * whole total, and nothing is charged until it is completed. A payer who wants another plugin starts
 * another checkout. It is begun only at a plugin the payment settings offer for it (PAY-4): the recurring
 * column where it saves a method, as the purchase's `checkoutUse` says, and the column of single payments
 * otherwise. A purchase is reached by its secret, so it is always the buyer's own.
 *
 * Anyone may call it with the purchase's secret: a purchase is reached by its secret and by nobody's
 * permission. It asks the checkout guard, counted by the caller's address, the email typed and the event
 * the purchase is for; a buyer signed in and buying for themselves is counted as themselves alone. A caller
 * who is somebody, a person signed in, a personal token or a key calling for itself, is never asked a
 * challenge. The card
 * entered is saved where the purchase's type saves it, unless the buyer on record has a saved method
 * already, which they keep. It is refused without an `Idempotency-Key`. A discount code kept with the purchase
 * that no longer holds is taken off, and the checkout is for the total without it. A buyer on record's credit
 * comes off the total (PAY-32): the first checkout keeps it as the purchase's hold, so nothing else spends it,
 * and the checkout is for the rest, `amountDue`; one the credit covers is completed instead. A start sends
 * what is due as the purchase's read gave the caller, `expectedTotal`, and where what the checkout would be for
 * now is not that amount it is refused `priceChanged` with the new amount, and nothing is written.
 */
final readonly class StartPurchaseCheckout
{
    /**
     * @param  Purchases  $purchases  The guard's attempt.
     * @param  PurchaseCheckouts  $checkouts  Begins it.
     * @param  PurchaseCallers  $callers  The reauthentication of its secret and the caller.
     * @param  PaymentPluginOffers  $offers  The plugins offered for it.
     */
    public function __construct(
        private Purchases $purchases,
        private PurchaseCheckouts $checkouts,
        private PurchaseCallers $callers,
        private PaymentPluginOffers $offers,
    ) {}

    /**
     * Start it.
     *
     * @param  StartPurchaseCheckoutRequest  $request  The secret, the plugin, and how.
     * @param  Purchase  $purchaseId  The purchase the path named.
     * @return CheckoutsStarted|Refusal A refusal with code `notFound` for a wrong secret; `pluginNotOffered`
     *                                  for a plugin not offered for it; `purchaseExpired`, `paymentUnderWay`,
     *                                  `priceUnavailable`, `currencyRefused`, `priceChanged`,
     *                                  `nothingOwed`, `agreementNeeded`, what its type refuses now,
     *                                  `methodAlreadySaved`, `invalidArgument` for a card to save for a buyer not
     *                                  on record, and each refusal of beginning a checkout.
     */
    public function __invoke(StartPurchaseCheckoutRequest $request, Purchase $purchaseId): CheckoutsStarted|Refusal
    {
        $proven = $this->callers->proven($request, $purchaseId, $request->secret());
        if ($proven instanceof Refusal) {
            return $proven;
        }
        // A purchase is always the buyer's own: one that saves a method asks the recurring column (PAY-4).
        $use = PaymentPluginUse::forCheckout(false, $purchaseId->saves_method || $request->saveMethod(), []);
        $plugin = $this->offers->offeredFor($request->pluginId(), $use);
        if ($plugin instanceof Refusal) {
            return $plugin;
        }
        $attempt = $this->purchases->attemptOf($purchaseId, $this->callers->addressOf($request), $this->callers->isBuyerSignedIn($request, $purchaseId))
            ->withCaller($this->callers->isSomebody($request));
        $started = $this->checkouts->begin(
            $purchaseId,
            $plugin,
            $use,
            $request->saveMethod(),
            $request->returnAddress(),
            $request->cancelAddress(),
            $request->returnState(),
            $attempt,
            $request->challengeAnswer(),
            $this->callers->personOf($request),
            $request->expectedTotal(),
        );

        return $started instanceof Refusal ? $started : CheckoutsStarted::of($started);
    }
}
