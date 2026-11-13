<?php

declare(strict_types=1);

namespace App\Http\Resources\Jobs;

/**
 * One page of the jobs that can be scheduled (docs/design.md OPS-12, API-5).
 */
final readonly class SchedulableJobList
{
    /**
     * @param  list<SchedulableJob>  $items  The jobs, by key.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
