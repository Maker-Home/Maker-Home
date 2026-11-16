<?php

declare(strict_types=1);

namespace App\Http\Resources\Metrics;

/**
 * One page of the metrics the caller may be given (docs/design.md REP-1, API-5).
 */
final readonly class MetricList
{
    /**
     * @param  list<Metric>  $items  The metrics, by key.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
