<?php

declare(strict_types=1);

namespace Tests\Support\Metrics;

use App\Contracts\Metrics\MetricSource;
use App\Support\Metrics\MetricDefinition;
use App\Support\Metrics\MetricValue;

/**
 * A metric source for tests: it answers the metrics and the values it was given, runs no statement, and
 * records the keys each reading was asked for.
 */
final class SampleMetricSource implements MetricSource
{
    /** @var list<list<string>> The keys of each reading, in order. */
    public array $asked = [];

    /**
     * @param  list<MetricDefinition>  $definitions  Its metrics.
     * @param  array<string, MetricValue>  $values  The value of each, by key.
     */
    public function __construct(
        public array $definitions,
        public array $values,
    ) {}

    /**
     * Its metrics.
     *
     * @return list<MetricDefinition>
     */
    #[\Override]
    public function metrics(): array
    {
        return $this->definitions;
    }

    /**
     * One, the least a source may state.
     */
    #[\Override]
    public function statements(): int
    {
        return 1;
    }

    /**
     * The values it was given for the keys asked.
     *
     * @param  list<string>  $keys  The keys asked for.
     * @param  \DateTimeImmutable  $now  The moment, which it does not read.
     * @return list<MetricValue>
     */
    #[\Override]
    public function read(array $keys, \DateTimeImmutable $now): array
    {
        $this->asked[] = $keys;

        return array_values(array_filter(array_map(fn (string $key): ?MetricValue => $this->values[$key] ?? null, $keys)));
    }
}
