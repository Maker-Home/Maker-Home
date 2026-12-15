<?php

declare(strict_types=1);

namespace App\Enums\Sessions;

/**
 * What the press that confirms the address of a registration's confirmation did with the account
 * (docs/design.md EVT-4, D214, SEC-32): kept once, on the first press, and answered again on every later one.
 */
enum RegistrationAccountOutcome: string
{
    /** Nobody is on file with the address, and it is now the sign-in address of the record the purchase made. */
    case Created = 'created';

    /** One record is on file with the address, and the registrations are now that record's. */
    case Linked = 'linked';

    /** More than one record is on file, the buyer's address is no longer the one the purchase was made with, or the registration was one an admin made for a person on record: nothing moved. */
    case NotLinked = 'notLinked';
}
