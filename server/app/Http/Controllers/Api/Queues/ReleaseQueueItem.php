<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Queues;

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
 * Give a queue item back (docs/design.md QUE-2): the caller lets go of an item they took. An item nobody
 * holds is given back with nothing changed; one another person holds is refused.
 */
final readonly class ReleaseQueueItem
{
    /**
     * @param  QueueItems  $items  The queue's items.
     * @param  CallingPerson  $callers  Who gives it back.
     * @param  NamesShown  $names  Whether the caller is given the item.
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
     * @return null|Refusal A refusal with code `takenByAnother` when another person holds it, or `notFound`
     *                      for an item the caller is not given.
     */
    public function __invoke(Request $request, QueueInPath $queueKey, QueueItemInPath $queueItemId): ?Refusal
    {
        if (! $this->names->gives(Caller::of($request), $queueItemId)) {
            return StandardRefusals::notFound();
        }
        $released = $this->items->release($queueItemId, $this->callers->of($request));

        return $released instanceof Refusal ? $released : null;
    }
}
