<?php

declare(strict_types=1);

namespace App\Http\Resources\Jobs;

/**
 * One page of the runs of scheduled jobs (docs/design.md OPS-12, API-5).
 */
final readonly class ScheduledJobRunList
{
    /**
     * @param  list<ScheduledJobRun>  $items  The runs, the newest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
