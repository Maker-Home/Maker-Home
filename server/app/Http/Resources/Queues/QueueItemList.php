<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

/**
 * One page of a queue's items (docs/design.md QUE-2, API-5).
 */
final readonly class QueueItemList
{
    /**
     * @param  list<QueueItem>  $items  The items, the oldest first.
     * @param  ?string  $nextCursor  The cursor of the next page; null on the last page.
     */
    public function __construct(
        public array $items,
        public ?string $nextCursor,
    ) {}
}
