<?php

declare(strict_types=1);

namespace App\Enums\Metrics;

/**
 * How a metric's value is read (docs/design.md REP-1).
 */
enum MetricUnit: string
{
    /** A count of things. */
    case Count = 'count';

    /** An amount of money, in minor units of the metric's currency. */
    case Money = 'money';
}
