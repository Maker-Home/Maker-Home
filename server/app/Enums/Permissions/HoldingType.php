<?php

declare(strict_types=1);

namespace App\Enums\Permissions;

/**
 * The two types of holding through which a person holds a permission (docs/design.md PRM-1, PRM-4): a
 * role given by appointment, or a certification earned by training while it counts (CERT-6). Each names
 * the table its rows are in, and the working table its last use is stamped in (PRM-8).
 */
enum HoldingType: string
{
    /** A holding of a role: a row of `role_grants`. */
    case RoleGrant = 'roleGrant';

    /** A holding of a certification: a row of `certification_holdings`. */
    case CertificationHolding = 'certificationHolding';
}
