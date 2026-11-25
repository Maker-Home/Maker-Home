<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Contracts\PathRecordResolver;
use App\Support\Queues\QueueInPath;
use App\Support\Queues\QueueItemInPath;

/**
 * Resolves `queueItemId` in a path (docs/design.md QUE-2, SEC-10): an item of the queue named before it,
 * while it is in that queue now. An item that has left, like one that never was, is not found. The
 * queue's reader reads the one record named, so the work done before the permission step is small and
 * the same whatever the queue holds.
 */
final readonly class QueueItemPathResolver implements PathRecordResolver
{
    /**
     * @param  QueueItems  $items  The queues' items.
     */
    public function __construct(private QueueItems $items) {}

    /**
     * The item an id names, in the queue the path named before it.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  The queue, as `queueKey`.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?QueueItemInPath
    {
        $queue = $resolvedBefore['queueKey'] ?? null;

        return $queue instanceof QueueInPath ? $this->items->find($queue, $value) : null;
    }

    /**
     * The record it is a part of: it narrows to the `queueKey` before it, and answers another's as none.
     */
    #[\Override]
    public function partOf(): string
    {
        return 'queueKey';
    }
}
