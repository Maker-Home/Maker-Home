<?php

declare(strict_types=1);

namespace App\Support\Admin\Home;

use App\ApiClient\Metric;
use App\ApiClient\MetricUnit;
use App\Support\Admin\MoneyAmount;

/**
 * A metric's number as the admin's home writes it (docs/design.md REP-1): a part of a whole as a whole
 * percent, money with its currency's sign, a count with a comma between thousands, and a count that
 * stopped at its ceiling as "More than" that number.
 */
final class MetricShown
{
    /**
     * The number in words.
     *
     * @param  Metric  $metric  The metric, as listMetrics answers it.
     */
    public static function of(Metric $metric): string
    {
        if ($metric->total !== null && $metric->total > 0) {
            $shown = intdiv($metric->value * 100 + intdiv($metric->total, 2), $metric->total).'%';
        } elseif ($metric->unit === MetricUnit::Money && $metric->currency !== null) {
            $shown = MoneyAmount::spoken($metric->value, $metric->currency);
        } else {
            $shown = number_format($metric->value);
        }

        return $metric->valueIsMore ? 'More than '.$shown : $shown;
    }
}
