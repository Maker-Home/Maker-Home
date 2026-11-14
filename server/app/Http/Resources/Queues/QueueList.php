<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

/**
 * One page of the caller's queues (docs/design.md QUE-1, API-5).
 */
final readonly class QueueList
{
    /**
     * @param  list<QueueSummary>  $items  The queues, in the catalogue's order.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
