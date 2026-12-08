<?php

declare(strict_types=1);

namespace App\Enums\Violations;

/**
 * What a line of a person's activity of the type violation says happened (docs/design.md VIO-7, ADM-2).
 */
enum ViolationActivity: string
{
    /** A violation was recorded on the person. */
    case Recorded = 'recorded';

    /** A violation of the person's was withdrawn. */
    case Withdrawn = 'withdrawn';
}
