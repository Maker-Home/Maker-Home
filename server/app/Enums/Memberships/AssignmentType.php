<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

/**
 * Why an admin gave a membership without charge (docs/design.md MEM-11, D146).
 */
enum AssignmentType: string
{
    /** Paid for by a sponsor. */
    case Sponsored = 'sponsored';

    /** Given as a scholarship. */
    case Scholarship = 'scholarship';

    /** Given for volunteering. */
    case Volunteer = 'volunteer';
}
