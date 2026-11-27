<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Models\Payments\Charge;
use App\Models\Registrations\Registration;
use App\Support\Memberships\Money;
use App\Support\Purchases\StartedPurchase;

/**
 * What a change of a registration's pricing level did (docs/design.md EVT-44): changed it at once, giving
 * back what the new level costs less, or opened a purchase that pays what it costs more, the registration
 * keeping its level until the purchase is paid, or charged the payer's saved method for it, the registration
 * keeping its level until the charge succeeds.
 */
final readonly class PricingLevelChanged
{
    /**
     * @param  Registration  $registration  The registration as it stands.
     * @param  ?Money  $givenBack  What went back to the method that paid, tax included; null for nothing.
     * @param  ?Money  $heldAsCredit  What went back as credit the payer can spend at once; null for nothing.
     * @param  ?StartedPurchase  $purchase  The purchase that pays the difference, with its secret; null where it changed at once or the saved method pays it.
     * @param  ?Charge  $charge  The charge of the payer's saved method that pays the difference, not yet settled; null where none was ordered.
     */
    public function __construct(
        public Registration $registration,
        public ?Money $givenBack,
        public ?Money $heldAsCredit,
        public ?StartedPurchase $purchase,
        public ?Charge $charge = null,
    ) {}
}
