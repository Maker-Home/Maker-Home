<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

/**
 * Who bills a membership (docs/design.md MIG-14): exactly one system, at every moment. While the import
 * source bills it, that system is in charge of its dates and standing, which are then written here only
 * by the import and by an admin's assignment (MIG-25).
 */
enum MembershipBiller: string
{
    /** This system bills it and is in charge of its dates. */
    case Here = 'here';

    /** The system being left bills it; its dates come in through the import. */
    case ImportSource = 'importSource';
}
