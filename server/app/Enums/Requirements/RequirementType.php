<?php

declare(strict_types=1);

namespace App\Enums\Requirements;

/**
 * A type of what a person must have before a certification is granted to them (docs/design.md CERT-15).
 */
enum RequirementType: string
{
    /** An agreement the person is current in: its version in force signed, by a guardian too for a minor. */
    case Agreement = 'agreement';

    /** A check of the person's government ID on record. */
    case IdentityCheck = 'identityCheck';

    /** A credential of the person's: an access card assigned to them, a badge they enrolled and used, or either. */
    case Credential = 'credential';
}
