<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Contracts\PathRecordAnswer;
use App\Http\Controllers\Api\Queues\ReadQueue;
use App\Http\Resources\Queues\Queue;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Queues\QueueInPath;

/**
 * A queue as its read gives it to the caller, built again under its record's lock, for the check of a change
 * of its settings' `If-Match` (docs/design.md API-26, QUE-3): its record locked as the change locks it, and
 * what {@see ReadQueue} answers of the queue as it then stands. A caller without the read's permission drew no
 * version, and is asked no tag.
 */
final readonly class QueueRecordAnswer implements PathRecordAnswer
{
    /** The path parameter that names a queue. */
    public const string PARAMETER = 'queueKey';

    /**
     * @param  QueueSettings  $settings  Holds the queue's record, and gives the queue as it then stands.
     * @param  QueueItems  $items  Counts its items.
     * @param  QueueItemsGiven  $shown  Which items the caller is given.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private QueueSettings $settings,
        private QueueItems $items,
        private QueueItemsGiven $shown,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the queue the path names, and answer it as its read would; nothing where the read would refuse.
     *
     * @param  ResolvedPath  $path  The path's records, the queue among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndAnswer(ResolvedPath $path, Caller $caller): ?Queue
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof QueueInPath || ! $this->reads->holdsFor($caller, ReadQueue::class, $named)) {
            return null;
        }
        $queue = $this->settings->lock($named->declaration);

        return Queue::of($queue, $this->items->summary($queue, $this->shown->itemsGiven($caller, $queue->declaration->key)));
    }
}
