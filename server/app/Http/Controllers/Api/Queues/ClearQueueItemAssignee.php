<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Queues;

use App\Http\Resources\Queues\QueueItem;
use App\Services\Permissions\PersonMentions;
use App\Services\Queues\QueueItems;
use App\Services\Queues\QueueItemsGiven;
use App\Support\Api\Caller;
use App\Support\Queues\QueueInPath;
use App\Support\Queues\QueueItemInPath;
use Illuminate\Http\Request;

/**
 * Unassign a queue item (docs/design.md QUE-2): a page of the queue sends it when a person presses
 * Unassign. Anyone who works the queue clears the assignee, whoever it is; an item assigned to nobody is
 * unassigned with nothing changed. The item answers as it now stands, with its new tag.
 */
final readonly class ClearQueueItemAssignee
{
    /**
     * @param  QueueItems  $items  The queue's items.
     * @param  QueueItemsGiven  $given  Which items, and which facts that lead to where one is worked, the caller is given.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     */
    public function __construct(
        private QueueItems $items,
        private QueueItemsGiven $given,
        private PersonMentions $mentions,
    ) {}

    /**
     * Unassign it.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  QueueInPath  $queueKey  The queue the path named.
     * @param  QueueItemInPath  $queueItemId  The item the path named, in the queue now.
     */
    public function __invoke(Request $request, QueueInPath $queueKey, QueueItemInPath $queueItemId): QueueItem
    {
        return QueueItem::of($queueKey->declaration->key, $this->items->unassign($queueItemId), $this->mentions->givenTo(Caller::of($request)), $this->given->factsFor(Caller::of($request)));
    }
}
