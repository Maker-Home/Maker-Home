<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

/**
 * Why an admin gave a membership without charge (docs/design.md MEM-11, D146).
 */
enum AssignmentKind: string
{
    case Sponsored = 'sponsored';
    case Scholarship = 'scholarship';
    case Volunteer = 'volunteer';
}
