<?php

declare(strict_types=1);

namespace App\Enums\IdentityChecks;

/**
 * The type of identity document a check looked at (docs/design.md MEM-18): a government ID, or a
 * proof of address where the ID does not show a local one.
 */
enum IdentityDocumentType: string
{
    /** A driver license. */
    case DrivingLicense = 'drivingLicense';

    /** A government ID card that is not a driver license. */
    case IdCard = 'idCard';

    /** A passport. */
    case Passport = 'passport';

    /** A document that shows the person's local address, where their ID does not. */
    case ProofOfAddress = 'proofOfAddress';
}
