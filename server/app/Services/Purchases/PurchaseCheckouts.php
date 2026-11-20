<?php

declare(strict_types=1);

namespace App\Services\Purchases;

use App\Contracts\Payments\CheckoutAttempt;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Checkouts\CheckoutMethodSaving;
use App\Enums\Checkouts\CheckoutPurpose;
use App\Models\People\Person;
use App\Models\Purchases\Purchase;
use App\Services\Checkouts\Checkouts;
use App\Services\Payments\PaymentMethods;
use App\Support\ActedBy;
use App\Support\Api\StandardRefusals;
use App\Support\Checkouts\CheckoutBeginning;
use App\Support\Checkouts\StartedCheckout;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Ledger\ShownTotal;
use App\Support\Memberships\Money;
use App\Support\Purchases\PurchaseTypes;
use App\Support\Refusal;

/**
 * Beginning a checkout of a purchase (docs/design.md PAY-2, PAY-9, PAY-16, PAY-17, SEC-12): under the type's
 * locks and the purchase's, it asks in order that the purchase is open and that no charge for it is under
 * way; it takes off a discount code that no longer holds and keeps the price without it; it asks that there
 * is something to pay, that every required agreement is signed and what its type refuses now; it holds the
 * total to the one the caller was shown ({@see ShownTotal}) and claims the use of the code it keeps; then it
 * begins a checkout of the purchase's whole total, which asks all that beginning a checkout asks, the guard among them. A purchase may have
 * several checkouts, one after another. Any refusal undoes all of it with the operation's transaction.
 *
 * The card entered is saved where the purchase's type saves it, unless the buyer on record has a saved
 * method already, which they keep. For a purchase that does not save it, a buyer on record with none may
 * ask to save it, and a buyer not on record may not.
 */
final readonly class PurchaseCheckouts
{
    /**
     * @param  Purchases  $purchases  The purchase and its checks.
     * @param  PurchaseTypes  $types  Its type's locks and description.
     * @param  Checkouts  $checkouts  Begins the checkout.
     * @param  PaymentMethods  $methods  Whether the buyer has a saved method.
     * @param  PurchasePrices  $prices  Takes off a discount code that no longer holds.
     */
    public function __construct(
        private Purchases $purchases,
        private PurchaseTypes $types,
        private Checkouts $checkouts,
        private PaymentMethods $methods,
        private PurchasePrices $prices,
    ) {}

    /**
     * Begin a checkout of a purchase, inside the operation's transaction.
     *
     * @param  Purchase  $purchase  The purchase, its secret proven.
     * @param  InstalledPlugin  $plugin  The plugin on offer.
     * @param  bool  $saveMethod  Whether the caller asks to save the card entered.
     * @param  ?string  $returnAddress  A redirect's return address.
     * @param  ?string  $cancelAddress  A redirect's cancel address.
     * @param  ?string  $state  A redirect's state.
     * @param  CheckoutAttempt  $attempt  Who starts it, as the checkout guard counts it.
     * @param  ?string  $challengeAnswer  The answer to the guard's challenge; null for none.
     * @param  ?Person  $startedBy  The person calling; null for a caller with no person.
     * @param  Money  $shown  The total the caller was shown, which the checkout is begun for or is refused.
     * @return StartedCheckout|Refusal A refusal with code `purchaseExpired`, `paymentUnderWay`,
     *                                 `priceUnavailable` or `currencyRefused` where the price quote refuses
     *                                 to price it without a code that no longer holds, `nothingOwed`,
     *                                 `agreementNeeded`, what its type answers, `malformed` for a buyer not
     *                                 on record who asks to save the card, `methodAlreadySaved`,
     *                                 `priceChanged` with the total where it is not the one shown, and each
     *                                 refusal of beginning a checkout.
     */
    public function begin(Purchase $purchase, InstalledPlugin $plugin, bool $saveMethod, ?string $returnAddress, ?string $cancelAddress, ?string $state, CheckoutAttempt $attempt, ?string $challengeAnswer, ?Person $startedBy, Money $shown): StartedCheckout|Refusal
    {
        $type = $this->types->of($purchase->type);
        if ($purchase->completed_at === null && $purchase->unfulfilled_reason === null) {
            $type->lockForPlacing($this->purchases->facts($purchase));
        }
        $locked = $this->purchases->locked($purchase);
        $refused = $this->purchases->refusalToPayFirst($locked)
            ?? $this->prices->dropDeadCode($locked)
            ?? $this->nothingToPay($locked)
            ?? $this->purchases->refusalToPay($locked);
        if ($refused !== null) {
            return $refused;
        }
        $facts = $this->purchases->facts($locked);
        $saving = $this->savingOf($locked, $facts->buyer, $saveMethod);
        if ($saving instanceof Refusal) {
            return $saving;
        }
        $changed = ShownTotal::refusal($shown, $locked->total_amount, $locked->currency) ?? $this->claimed($locked, $shown);
        if ($changed !== null) {
            return $changed;
        }

        return $this->checkouts->begin(new CheckoutBeginning(
            $facts->buyer,
            [],
            $plugin,
            CheckoutPurpose::Purchase,
            $saving,
            $type->description($facts),
            $returnAddress,
            $cancelAddress,
            $state,
            $attempt,
            $challengeAnswer,
            $startedBy === null ? null : ActedBy::person($startedBy),
            null,
            $locked,
        ));
    }

    /**
     * Claim the use of the discount code a purchase keeps, which it holds while it is open. Where the claim
     * is refused because the code's last use went to another order at that moment, the code is taken off
     * and the purchase priced without it, and that total is held to the one shown again.
     *
     * @param  Purchase  $purchase  The purchase, locked.
     * @param  Money  $shown  The total the caller was shown.
     * @return ?Refusal A refusal with code `priceChanged` with the total without the code, or what the price
     *                  quote refuses; null where the use is claimed or there is none to claim.
     */
    private function claimed(Purchase $purchase, Money $shown): ?Refusal
    {
        if ($this->prices->claim($purchase) === null) {
            return null;
        }

        return $this->prices->dropDeadCode($purchase)
            ?? ShownTotal::refusal($shown, $purchase->total_amount, $purchase->currency)
            ?? $this->prices->claim($purchase);
    }

    /**
     * The refusal of a purchase with nothing to pay, which is completed instead; null where it has
     * something to pay.
     *
     * @param  Purchase  $purchase  The purchase, locked, priced as it is paid.
     */
    private function nothingToPay(Purchase $purchase): ?Refusal
    {
        if ($purchase->total_amount === 0) {
            return new Refusal(RefusalCode::NothingOwed, 'Nothing is owed on this, so there is nothing to pay. Complete it instead.', 'The purchase\'s total is nothing: complete it with completePurchase.');
        }

        return null;
    }

    /**
     * What the checkout does with the card entered.
     *
     * @param  Purchase  $purchase  The purchase.
     * @param  ?Person  $buyer  The buyer on record; null for one not on record.
     * @param  bool  $asked  Whether the caller asks to save it.
     */
    private function savingOf(Purchase $purchase, ?Person $buyer, bool $asked): CheckoutMethodSaving|Refusal
    {
        $hasSaved = $buyer !== null && $this->methods->savedFor($buyer) !== null;
        if ($purchase->saves_method) {
            return $hasSaved ? CheckoutMethodSaving::None : CheckoutMethodSaving::Save;
        }
        if (! $asked) {
            return CheckoutMethodSaving::None;
        }
        if ($buyer === null) {
            return StandardRefusals::malformed(['saveMethod' => 'A card is saved only for a buyer who is signed in.'], 'A buyer not on record has nobody to save a method for.');
        }
        if ($hasSaved) {
            return new Refusal(RefusalCode::MethodAlreadySaved, 'A payment method is saved already. Replace it instead.', 'The buyer has a saved method: replace it with replacePaymentMethod, which asks a reauthentication (PAY-46).');
        }

        return CheckoutMethodSaving::Save;
    }
}
