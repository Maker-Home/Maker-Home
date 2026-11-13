<?php

declare(strict_types=1);

namespace App\Enums\People;

/**
 * Why one person looks like another (docs/design.md MEM-14). Each is a warning for an admin to weigh,
 * never a decision.
 */
enum DuplicateReason: string
{
    /** The same name, ignoring case, and the same date of birth. */
    case NameAndDateOfBirth = 'nameAndDateOfBirth';

    /** An email address in common, ignoring case. */
    case Email = 'email';

    /** A phone number in common, comparing its digits only. */
    case Phone = 'phone';

    /** The same first line of a postal address and the same postal code. */
    case PostalAddress = 'postalAddress';
}
