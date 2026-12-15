<?php

declare(strict_types=1);

namespace App\Http\Resources\Registrations;

use App\Enums\Sessions\RegistrationAccountOutcome;
use App\Support\Registrations\AddressConfirmed;

/**
 * What the press that confirms a registration's address came to, as the API gives it (docs/design.md
 * EVT-4, D214, SEC-32): when the address was first proven, and what was done with the account. It names
 * nobody, and a second press answers the same.
 */
final readonly class RegistrationAddressConfirmation
{
    /**
     * @param  ?\DateTimeInterface  $confirmedAt  When the address was first proven. Null where it was not, as for a buyer whose address is no longer the one the purchase was made with.
     * @param  RegistrationAccountOutcome  $account  What was done with the account: the address is now the sign-in address of the record the purchase made, the registrations are now the one record on file's, or nothing moved.
     */
    public function __construct(
        public ?\DateTimeInterface $confirmedAt,
        public RegistrationAccountOutcome $account,
    ) {}

    /**
     * The answer for a press.
     *
     * @param  AddressConfirmed  $confirmed  What it came to.
     */
    public static function of(AddressConfirmed $confirmed): self
    {
        return new self($confirmed->confirmedAt, $confirmed->account);
    }
}
