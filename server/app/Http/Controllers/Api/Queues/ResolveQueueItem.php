<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Queues;

use App\Http\Middleware\AnswerStatus;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Queues\QueueItems;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Queues\QueueInPath;
use App\Support\Queues\QueueItemInPath;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Resolve a queue item (docs/design.md QUE-2, LOG-5, SEC-28): a page of the system faults or the security
 * events queue sends it when a person presses Resolve. Only those two queues' items have no fact that
 * changes, so only they are resolved; every other queue's item leaves when its fact changes and is refused.
 * A resolution covers every occurrence of the item so far, so the item leaves the queue and its count at
 * once, and an occurrence after it makes the item again, marked as come back. The log lines, the jobs and
 * the counts stay as they are. A key's resolution is kept as the key's. Nothing is left to answer
 * ({@see AnswerStatus}, 204).
 */
final readonly class ResolveQueueItem
{
    /**
     * @param  QueueItems  $items  The queue's items.
     * @param  ActedByCaller  $actors  Who resolves it: the caller's person, or an integration key.
     */
    public function __construct(
        private QueueItems $items,
        private ActedByCaller $actors,
    ) {}

    /**
     * Resolve it.
     *
     * @param  Request  $request  The request, which carries the caller.
     * @param  QueueInPath  $queueKey  The queue the path named.
     * @param  QueueItemInPath  $queueItemId  The item the path named, in the queue now.
     * @return null|Refusal Nothing, once resolved; a refusal with code `queueItemLeavesByFact` for an item of a
     *                      queue whose items leave when their fact changes.
     */
    public function __invoke(Request $request, QueueInPath $queueKey, QueueItemInPath $queueItemId): ?Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $resolved = $this->items->resolve($queueItemId, $by);

        return $resolved instanceof Refusal ? $resolved : null;
    }
}
