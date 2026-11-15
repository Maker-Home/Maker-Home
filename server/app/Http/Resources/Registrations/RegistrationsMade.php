<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Http\Resources\Payments\PaymentsCharge;

/**
 * What a call to register made, as the API gives it (docs/design.md EVT-3, PAY-16): a registration for each
 * person, the person the call named first, and the charge ordered for their seats, not yet settled, which
 * the client reads until it is; none where there was nothing to pay, or an admin left an invoice to pay.
 * Should the charge fail or be dropped, the registrations are canceled and their seats let go.
 */
final readonly class RegistrationsMade
{
    /**
     * @param  list<Registration>  $registrations  The registrations, the person the call named first.
     * @param  ?PaymentsCharge  $charge  The charge ordered; null for none.
     */
    public function __construct(
        public array $registrations,
        public ?PaymentsCharge $charge,
    ) {}
}
