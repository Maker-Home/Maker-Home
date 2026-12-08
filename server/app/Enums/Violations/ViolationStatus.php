<?php

declare(strict_types=1);

namespace App\Enums\Violations;

/**
 * Where a violation stands now (docs/design.md VIO-3), worked out when asked and never stored (P6).
 */
enum ViolationStatus: string
{
    /** It counts for its points: it has happened, its days have not run, and it is not withdrawn. */
    case Counting = 'counting';

    /** Its days have run, so it counts for nothing and stays on the record. */
    case Expired = 'expired';

    /** It was withdrawn, so it counts for nothing from then and stays on the record. */
    case Withdrawn = 'withdrawn';
}
