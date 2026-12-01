<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Queues;

use App\Http\Resources\Queues\QueueItem;
use App\Services\People\CallingPerson;
use App\Services\Permissions\PersonMentions;
use App\Services\Queues\QueueItems;
use App\Services\Queues\QueueItemsGiven;
use App\Support\Api\Caller;
use App\Support\Queues\QueueInPath;
use App\Support\Queues\QueueItemInPath;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Take a queue item (docs/design.md QUE-2): it is marked as the caller's, so that two people do not work
 * the same one. Taking one's own item again changes nothing. Of two people taking one item at once, one
 * takes it and the other is refused.
 */
final readonly class TakeQueueItem
{
    /**
     * @param  QueueItems  $items  The queue's items.
     * @param  CallingPerson  $callers  Who takes it.
     * @param  QueueItemsGiven  $given  Which items, and which facts that lead to where one is worked, the caller is given.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     */
    public function __construct(
        private QueueItems $items,
        private CallingPerson $callers,
        private QueueItemsGiven $given,
        private PersonMentions $mentions,
    ) {}

    /**
     * Take it.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  QueueInPath  $queueKey  The queue the path named.
     * @param  QueueItemInPath  $queueItemId  The item the path named, in the queue now.
     * @return QueueItem|Refusal A refusal with code `takenByAnother` when another person holds it.
     */
    public function __invoke(Request $request, QueueInPath $queueKey, QueueItemInPath $queueItemId): QueueItem|Refusal
    {
        $taken = $this->items->take($queueItemId, $this->callers->of($request));
        if ($taken instanceof Refusal) {
            return $taken;
        }

        return QueueItem::of($queueKey->declaration->key, $taken, $this->mentions->givenTo(Caller::of($request)), $this->given->factsFor(Caller::of($request)));
    }
}
