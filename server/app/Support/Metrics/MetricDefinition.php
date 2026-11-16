<?php

declare(strict_types=1);

namespace App\Support\Metrics;

use App\Enums\Catalogue\Permission;
use App\Enums\Metrics\MetricUnit;

/**
 * What a metric is, as its source declares it (docs/design.md REP-1, P6): its key, its name for a person,
 * the written definition of what it counts, how its value is read, and the permission of what it counts,
 * which a caller holds for every record to be given it.
 */
final readonly class MetricDefinition
{
    /**
     * @param  string  $key  Its key, lowerCamelCase and unique across every source: `membersInGoodStanding`.
     * @param  string  $name  What a person calls it.
     * @param  string  $definition  What is counted, in a sentence.
     * @param  MetricUnit  $unit  How its value is read.
     * @param  Permission  $permission  The permission of what it counts.
     */
    public function __construct(
        public string $key,
        public string $name,
        public string $definition,
        public MetricUnit $unit,
        public Permission $permission,
    ) {}
}
