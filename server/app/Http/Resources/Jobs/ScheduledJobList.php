<?php

declare(strict_types=1);

namespace App\Http\Resources\Jobs;

/**
 * One page of the scheduled jobs (docs/design.md OPS-12, API-5).
 */
final readonly class ScheduledJobList
{
    /**
     * @param  list<ScheduledJob>  $items  The built-in jobs by key, then the rows in the order they were made.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
