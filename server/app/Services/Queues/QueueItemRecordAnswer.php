<?php

declare(strict_types=1);

namespace App\Services\Queues;

use App\Contracts\PathRecordAnswer;
use App\Http\Controllers\Api\Queues\ListQueueItems;
use App\Http\Resources\Queues\QueueItem;
use App\Services\Permissions\PersonMentions;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;
use App\Support\Queues\QueueItemInPath;

/**
 * An item of a queue as a row of its queue's list gives it to the caller, built again under the item's lock,
 * for the check of the `If-Match` of an assignment, an unassignment or a resolution (docs/design.md API-26,
 * QUE-2): the lock each holds, and the row {@see ListQueueItems} gives, since an item has no read of one. A caller without the list's
 * permission drew no version, and is asked no tag.
 */
final readonly class QueueItemRecordAnswer implements PathRecordAnswer
{
    /** The path parameter that names an item of a queue. */
    public const string PARAMETER = 'queueItemId';

    /**
     * @param  QueueItems  $items  Holds the item, and gives it as it then stands.
     * @param  QueueItemsGiven  $shown  Which items, and which facts that lead to where one is worked, the caller is given.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the list declares.
     */
    public function __construct(
        private QueueItems $items,
        private QueueItemsGiven $shown,
        private PersonMentions $mentions,
        private ReadPermission $reads,
    ) {}

    /**
     * Lock the item the path names, and answer it as a row of its list; nothing where the list would refuse.
     *
     * @param  ResolvedPath  $path  The path's records, the item among them.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function lockAndAnswer(ResolvedPath $path, Caller $caller): ?QueueItem
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof QueueItemInPath || ! $this->reads->holdsFor($caller, ListQueueItems::class, $named)) {
            return null;
        }
        $this->items->lock($named);

        return QueueItem::of($named->queue->declaration->key, $this->items->state($named), $this->mentions->givenTo($caller), $this->shown->factsFor($caller));
    }
}
