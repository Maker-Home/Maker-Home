<?php

declare(strict_types=1);

namespace App\Support\Metrics;

/**
 * A metric's number as it was worked out when asked (docs/design.md REP-1, REP-9, P6): never stored.
 */
final readonly class MetricValue
{
    /**
     * @param  string  $key  The metric's key.
     * @param  int  $value  The count, or the amount in minor units.
     * @param  ?string  $currency  The ISO 4217 code of an amount; null for a count.
     * @param  ?int  $total  The whole the value is a part of; null where it is a part of none.
     * @param  ?int  $previousValue  The value over the whole period before; null where there is no period or none is worked out.
     * @param  ?string  $from  The first day of its period, `Y-m-d`; null for a number of now.
     * @param  ?string  $until  The last day of its period, `Y-m-d`; null for a number of now.
     * @param  bool  $valueIsMore  Whether the counting stopped at its ceiling, so the real number is more.
     */
    public function __construct(
        public string $key,
        public int $value,
        public ?string $currency = null,
        public ?int $total = null,
        public ?int $previousValue = null,
        public ?string $from = null,
        public ?string $until = null,
        public bool $valueIsMore = false,
    ) {}
}
