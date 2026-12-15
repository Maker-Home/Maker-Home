<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Enums\Sessions\RegistrationAccountOutcome;

/**
 * What the press that confirms a purchase's address came to (docs/design.md EVT-4, D214, SEC-32): when the
 * address was first proven, and what was done with the account.
 */
final readonly class AddressConfirmed
{
    /**
     * @param  ?\DateTimeInterface  $confirmedAt  When the address was first proven; null where it was not.
     * @param  RegistrationAccountOutcome  $account  What was done with the account.
     */
    public function __construct(
        public ?\DateTimeInterface $confirmedAt,
        public RegistrationAccountOutcome $account,
    ) {}
}
