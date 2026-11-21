<?php

declare(strict_types=1);

namespace App\Http\Resources\Metrics;

use App\Enums\Contract\StringFormat;
use App\Enums\Metrics\MetricUnit;
use App\Support\Contract\Derived;
use App\Support\Contract\Example;
use App\Support\Contract\Format;
use App\Support\Metrics\MetricDefinition;
use App\Support\Metrics\MetricValue;

/**
 * One metric (docs/design.md REP-1, REP-9, P6): one named number with its written definition, worked out
 * when it was asked for and never stored. It tells a count, and nothing of any one person.
 */
#[Example(['key' => 'membersInGoodStanding', 'name' => 'Members in good standing', 'definition' => 'People whose standing is good now.', 'unit' => 'count', 'value' => 142, 'currency' => null, 'total' => null, 'previousValue' => null, 'from' => null, 'until' => null, 'valueIsMore' => false])]
final readonly class Metric
{
    /**
     * @param  string  $key  Its key, lowerCamelCase.
     * @param  string  $name  What a person calls it.
     * @param  string  $definition  What is counted.
     * @param  MetricUnit  $unit  How `value` is read.
     * @param  int  $value  The count, or the amount in minor units. Derived.
     * @param  ?string  $currency  The ISO 4217 code, for money; null for a count.
     * @param  ?int  $total  The whole that `value` is a part of; null where it is a part of none. Derived.
     * @param  ?int  $previousValue  The value over the whole period before; null where there is no period or none is worked out. Derived.
     * @param  ?string  $from  The first day of the period; null for a number of now. Derived.
     * @param  ?string  $until  The last day of the period; null for a number of now. Derived.
     * @param  bool  $valueIsMore  Whether the counting stopped at its ceiling, so that the real number is more than `value`. Derived.
     */
    public function __construct(
        public string $key,
        public string $name,
        public string $definition,
        public MetricUnit $unit,
        #[Derived] public int $value,
        public ?string $currency,
        #[Derived] public ?int $total,
        #[Derived] public ?int $previousValue,
        #[Format(StringFormat::Date)] #[Derived] public ?string $from,
        #[Format(StringFormat::Date)] #[Derived] public ?string $until,
        #[Derived] public bool $valueIsMore,
    ) {}

    /**
     * The answer for a metric worked out now.
     *
     * @param  MetricDefinition  $definition  What it is.
     * @param  MetricValue  $value  Its number.
     */
    public static function of(MetricDefinition $definition, MetricValue $value): self
    {
        return new self(
            $definition->key,
            $definition->name,
            $definition->definition,
            $definition->unit,
            $value->value,
            $value->currency,
            $value->total,
            $value->previousValue,
            $value->from,
            $value->until,
            $value->valueIsMore,
        );
    }
}
