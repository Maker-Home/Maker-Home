<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Models\Payments\Charge;
use App\Models\Registrations\Registration;

/**
 * What a call to register made (docs/design.md EVT-3, PAY-16): a registration for each person, the person
 * the call named first, and the charge ordered for their seats, not yet settled; none where nothing was to
 * be paid, or an admin left an invoice to pay.
 */
final readonly class RegistrationsMade
{
    /**
     * @param  list<Registration>  $registrations  The registrations, the person the call named first.
     * @param  ?Charge  $charge  The charge ordered; null for none.
     */
    public function __construct(
        public array $registrations,
        public ?Charge $charge,
    ) {}
}
