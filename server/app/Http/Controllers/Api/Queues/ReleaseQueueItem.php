<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Queues;

use App\Http\Resources\Queues\QueueItem;
use App\Services\People\CallingPerson;
use App\Services\Queues\NamesShown;
use App\Services\Queues\QueueItems;
use App\Support\Api\Caller;
use App\Support\Queues\QueueInPath;
use App\Support\Queues\QueueItemInPath;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Give a queue item back (docs/design.md QUE-2, API-26): the caller lets go of an item they took, and is
 * answered the item as it now stands, with its new tag. An item nobody holds is given back with nothing
 * changed; one another person holds is refused.
 */
final readonly class ReleaseQueueItem
{
    /**
     * @param  QueueItems  $items  The queue's items.
     * @param  CallingPerson  $callers  Who gives it back.
     * @param  NamesShown  $names  Whose names the caller may see.
     */
    public function __construct(
        private QueueItems $items,
        private CallingPerson $callers,
        private NamesShown $names,
    ) {}

    /**
     * Give it back.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  QueueInPath  $queueKey  The queue the path named.
     * @param  QueueItemInPath  $queueItemId  The item the path named, in the queue now.
     * @return QueueItem|Refusal The item as it now stands; a refusal with code `takenByAnother` when another
     *                           person holds it.
     */
    public function __invoke(Request $request, QueueInPath $queueKey, QueueItemInPath $queueItemId): QueueItem|Refusal
    {
        $released = $this->items->release($queueItemId, $this->callers->of($request));
        if ($released instanceof Refusal) {
            return $released;
        }

        return QueueItem::of($queueKey->declaration->key, $this->items->state($queueItemId), $this->names->for(Caller::of($request)), $this->names->factsFor(Caller::of($request)));
    }
}
