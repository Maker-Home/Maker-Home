<?php

declare(strict_types=1);

namespace App\Enums\Violations;

/**
 * The threshold of points a person has reached now (docs/design.md VIO-3, VIO-4), worked out when asked and
 * never stored (P6). Reaching one applies nothing by itself.
 */
enum ViolationThreshold: string
{
    /** Their points are below both thresholds. */
    case None = 'none';

    /** Their points are at or over the suspension threshold and below the ending threshold. */
    case Suspend = 'suspend';

    /** Their points are at or over the ending threshold. */
    case End = 'end';
}
