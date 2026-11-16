<?php

declare(strict_types=1);

namespace App\Contracts\Metrics;

use App\Services\Metrics\MetricSources;
use App\Support\Metrics\MetricDefinition;
use App\Support\Metrics\MetricValue;

/**
 * A source of metrics (docs/design.md REP-1, P6, P12): what a part declares, in its own service provider,
 * through {@see MetricSources::add()}, for the numbers it counts. A metric is one named number with one
 * written definition, worked out each time it is asked for and never stored. A source says the most
 * statements one reading of it runs, whatever it is asked for, and bounds its own count: where it stops
 * at a ceiling, its value says so. A report that counts the same thing asks the source, so the number is
 * worked out one way wherever it is shown. A source reads and never writes, and decides nothing about
 * who may see a metric: the list asks the permission function.
 */
interface MetricSource
{
    /**
     * The metrics it counts.
     *
     * @return list<MetricDefinition>
     */
    public function metrics(): array;

    /**
     * The most statements one reading runs.
     */
    public function statements(): int;

    /**
     * Work out some of its metrics now.
     *
     * @param  list<string>  $keys  The keys asked for, each one of its metrics, each once.
     * @param  \DateTimeImmutable  $now  The moment the numbers are of.
     * @return list<MetricValue> One for each key asked for.
     */
    public function read(array $keys, \DateTimeImmutable $now): array;
}
