<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Queues;

use App\Services\People\CallingPerson;
use App\Services\Queues\QueueItems;
use App\Support\Queues\QueueInPath;
use App\Support\Queues\QueueItemInPath;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Give a queue item back (docs/design.md QUE-2): the caller lets go of an item they took. An item nobody
 * holds is given back with nothing changed; one another person holds is refused.
 */
final readonly class ReleaseQueueItem
{
    /**
     * @param  QueueItems  $items  The queue's items.
     * @param  CallingPerson  $callers  Who gives it back.
     */
    public function __construct(
        private QueueItems $items,
        private CallingPerson $callers,
    ) {}

    /**
     * Give it back.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  QueueInPath  $queueKey  The queue the path named.
     * @param  QueueItemInPath  $queueItemId  The item the path named, in the queue now.
     * @return null|Refusal A refusal with code `takenByAnother` when another person holds it.
     */
    public function __invoke(Request $request, QueueInPath $queueKey, QueueItemInPath $queueItemId): ?Refusal
    {
        $released = $this->items->release($queueItemId, $this->callers->of($request));

        return $released instanceof Refusal ? $released : null;
    }
}
