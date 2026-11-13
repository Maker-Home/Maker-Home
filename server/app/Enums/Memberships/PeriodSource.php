<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

/**
 * What recorded a paid span of a membership (docs/design.md MEM-6, MEM-11, MIG-14).
 */
enum PeriodSource: string
{
    /** A payment taken here. */
    case Payment = 'payment';

    /** The import, from the system being left. */
    case Import = 'import';

    /** An admin's assignment without charge (MEM-11). */
    case Assignment = 'assignment';
}
