<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Contracts\BilledRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Payments\PaymentsCharge;
use App\Http\Resources\Purchases\PurchaseStarted;
use App\Support\Api\Visibility;
use App\Support\Contract\AlwaysPresent;
use App\Support\PublicId;

/**
 * A change of a registration's pricing level, as the API gives it (docs/design.md EVT-44, PAY-24). Where
 * the new level costs the same or less, the registration has changed, and what costs less is given back as a
 * cancel gives back: `givenBack` to the method that paid, and `heldAsCredit` as credit the payer can spend at
 * once where it could not go back there. Where it costs more, the registration keeps its level and
 * `purchase` is the purchase that pays the difference, with its secret, given this once: it is paid as a
 * registration's own purchase is, and the registration takes the new level in the transaction that completes
 * it; or, where the call sent the amount shown, `charge` is the charge of the payer's saved method that
 * pays it, not yet settled, which the client reads until it is, and the registration takes the new level
 * when it succeeds. The same answer is given however often it is asked. It is the registered person's record; what is
 * given back is given only to a caller who may see their money, and to the payer it goes back to (SEC-10).
 */
final readonly class RegistrationPricingLevelChange implements BilledRecordAnswer
{
    /**
     * @param  Registration  $registration  The registration as it stands: at its new level where it changed, at its own where a purchase is to be paid first.
     * @param  ?Money  $givenBack  What is given back to the method that paid, tax included; null for nothing.
     * @param  ?Money  $heldAsCredit  What is given back as credit the payer can spend at once, where it could not go back to the method that paid; null for nothing.
     * @param  ?PurchaseStarted  $purchase  The purchase that pays what the new level costs more, with its secret; null where the registration changed at once.
     * @param  ?PaymentsCharge  $charge  The charge of the payer's saved method that pays what the new level costs more, not yet settled; null where none was ordered.
     * @param  ?PublicId  $payerId  Who pays the registration. Not a field of the answer.
     */
    public function __construct(
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public Registration $registration,
        #[Visibility(VisibilityClass::Money)] public ?Money $givenBack,
        #[Visibility(VisibilityClass::Money)] public ?Money $heldAsCredit,
        #[Visibility(VisibilityClass::Name)] #[AlwaysPresent] public ?PurchaseStarted $purchase,
        #[Visibility(VisibilityClass::Money)] public ?PaymentsCharge $charge = null,
        private ?PublicId $payerId = null,
    ) {}

    /**
     * The person it belongs to: the person registered.
     */
    #[\Override]
    public function belongsTo(): PublicId
    {
        return $this->registration->belongsTo();
    }

    /**
     * The person it is billed to: the registration's payer.
     */
    #[\Override]
    public function billedTo(): ?PublicId
    {
        return $this->payerId;
    }
}
