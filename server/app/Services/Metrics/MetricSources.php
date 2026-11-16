<?php

declare(strict_types=1);

namespace App\Services\Metrics;

use App\Contracts\Metrics\MetricSource;
use App\Support\Metrics\MetricDefinition;
use Closure;

/**
 * The catalogue of metrics (docs/design.md REP-1, P12): each part adds its sources from its own
 * service provider, as a closure that makes the source when the catalogue is first read, so that adding one
 * builds nothing at boot. It holds only what was added.
 *
 * A source is checked as it is first read: each metric's key lowerCamelCase and no other metric's, and a
 * reading that states it runs at least one statement. One that fails is a mistake in its part's code,
 * and reading the catalogue throws.
 */
final class MetricSources
{
    /** What a metric's key looks like. */
    private const string KEY_PATTERN = '/^[a-z][A-Za-z0-9]*$/';

    /** @var list<Closure(): MetricSource> What was added, not yet made. */
    private array $added = [];

    /** @var ?array<string, array{definition: MetricDefinition, source: MetricSource}> The metrics by key, in the order of their keys, once made. */
    private ?array $made = null;

    /**
     * Add a source.
     *
     * @param  Closure(): MetricSource  $source  Makes it.
     */
    public function add(Closure $source): void
    {
        $this->added[] = $source;
        $this->made = null;
    }

    /**
     * Every metric, by key, in the order of their keys, with its source.
     *
     * @return array<string, array{definition: MetricDefinition, source: MetricSource}>
     *
     * @throws \LogicException For a source that fails its checks.
     */
    public function all(): array
    {
        if ($this->made !== null) {
            return $this->made;
        }
        $made = [];
        foreach ($this->added as $make) {
            $source = $make();
            if ($source->statements() < 1) {
                throw new \LogicException('A metric source must state the statements one reading runs.');
            }
            foreach ($source->metrics() as $definition) {
                if (preg_match(self::KEY_PATTERN, $definition->key) !== 1) {
                    throw new \LogicException("The metric key {$definition->key} is not lowerCamelCase.");
                }
                if (isset($made[$definition->key])) {
                    throw new \LogicException("Two metrics have the key {$definition->key}.");
                }
                $made[$definition->key] = ['definition' => $definition, 'source' => $source];
            }
        }
        ksort($made, SORT_STRING);

        return $this->made = $made;
    }
}
