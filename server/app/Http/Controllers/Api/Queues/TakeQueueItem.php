<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Queues;

use App\Http\Resources\Queues\QueueItem;
use App\Services\People\CallingPerson;
use App\Services\Queues\NamesShown;
use App\Services\Queues\QueueItems;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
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
     * @param  NamesShown  $names  Whether the caller is given the item, and whose names they may see.
     */
    public function __construct(
        private QueueItems $items,
        private CallingPerson $callers,
        private NamesShown $names,
    ) {}

    /**
     * Take it.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  QueueInPath  $queueKey  The queue the path named.
     * @param  QueueItemInPath  $queueItemId  The item the path named, in the queue now.
     * @return QueueItem|Refusal A refusal with code `takenByAnother` when another person holds it, or
     *                           `notFound` for an item the caller is not given.
     */
    public function __invoke(Request $request, QueueInPath $queueKey, QueueItemInPath $queueItemId): QueueItem|Refusal
    {
        if (! $this->names->gives(Caller::of($request), $queueItemId)) {
            return StandardRefusals::notFound();
        }
        $taken = $this->items->take($queueItemId, $this->callers->of($request));
        if ($taken instanceof Refusal) {
            return $taken;
        }

        return QueueItem::of($queueKey->declaration->key, $taken, $this->names->for(Caller::of($request)));
    }
}
