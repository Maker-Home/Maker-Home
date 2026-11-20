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
use App\Support\Purchases\PurchaseTypes;
use App\Support\Refusal;

/**
 * Beginning a checkout of a purchase (docs/design.md PAY-2, PAY-9, SEC-12): under the type's locks and the
 * purchase's, it asks in order that the purchase is open, that no charge for it is under way, that there is
 * something to pay, that every required agreement is signed and what its type refuses now; then it begins a
 * checkout of the purchase's whole total, which asks all that beginning a checkout asks, the guard among
 * them. A purchase may have several checkouts, one after another.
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
     */
    public function __construct(
        private Purchases $purchases,
        private PurchaseTypes $types,
        private Checkouts $checkouts,
        private PaymentMethods $methods,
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
     * @return StartedCheckout|Refusal A refusal with code `purchaseExpired`, `paymentUnderWay`, `nothingOwed`,
     *                                 `agreementNeeded`, what its type answers, `malformed` for a buyer not
     *                                 on record who asks to save the card, `methodAlreadySaved`, and each
     *                                 refusal of beginning a checkout.
     */
    public function begin(Purchase $purchase, InstalledPlugin $plugin, bool $saveMethod, ?string $returnAddress, ?string $cancelAddress, ?string $state, CheckoutAttempt $attempt, ?string $challengeAnswer, ?Person $startedBy): StartedCheckout|Refusal
    {
        $type = $this->types->of($purchase->type);
        if ($purchase->completed_at === null && $purchase->unfulfilled_reason === null) {
            $type->lockForPlacing($this->purchases->facts($purchase));
        }
        $locked = $this->purchases->locked($purchase);
        $refused = $this->refusalBeforeType($locked) ?? $this->purchases->refusalToPay($locked);
        if ($refused !== null) {
            return $refused;
        }
        $facts = $this->purchases->facts($locked);
        $saving = $this->savingOf($locked, $facts->buyer, $saveMethod);
        if ($saving instanceof Refusal) {
            return $saving;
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
     * The refusals asked before the agreements and the type: one no longer open, one being paid, and one
     * with nothing to pay.
     *
     * @param  Purchase  $purchase  The purchase, locked.
     */
    private function refusalBeforeType(Purchase $purchase): ?Refusal
    {
        $refused = $this->purchases->refusalToPayFirst($purchase);
        if ($refused !== null) {
            return $refused;
        }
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
