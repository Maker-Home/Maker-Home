<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Queues;

use App\Http\Requests\Queues\ChangeQueueRequest;
use App\Http\Resources\Queues\Queue;
use App\Services\Queues\QueueItems;
use App\Services\Queues\QueueItemsGiven;
use App\Services\Queues\QueueSettings;
use App\Support\Api\Caller;
use App\Support\Queues\QueueInPath;
use App\Support\Refusal;

/**
 * Change a queue's settings (docs/design.md QUE-3, QUE-4, SLK-6, SLK-9, D155): the roles it is given to,
 * which changes who sees it, and whether it posts a daily summary or each new item to admin channels.
 * Only the queue's name and counts are posted, never anything personal.
 */
final readonly class ChangeQueue
{
    /**
     * @param  QueueSettings  $settings  What is set on the queue.
     * @param  QueueItems  $items  Counts its items.
     * @param  QueueItemsGiven  $shown  Which items the caller is given.
     */
    public function __construct(
        private QueueSettings $settings,
        private QueueItems $items,
        private QueueItemsGiven $shown,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeQueueRequest  $request  The roles and the posting.
     * @param  QueueInPath  $queueKey  The queue the path named.
     * @return Queue|Refusal A refusal with code `unknownReference` for a role not in use, or a shared
     *                       place at no transport that posts to one.
     */
    public function __invoke(ChangeQueueRequest $request, QueueInPath $queueKey): Queue|Refusal
    {
        $roles = $request->roles();
        if ($roles instanceof Refusal) {
            return $roles;
        }
        $posting = $request->posting();
        if ($posting instanceof Refusal) {
            return $posting;
        }
        $changed = $this->settings->change($queueKey, $roles, $posting);
        if ($changed instanceof Refusal) {
            return $changed;
        }

        return Queue::of($changed, $this->items->summary($changed, $this->shown->itemsGiven(Caller::of($request), $changed->declaration->key)));
    }
}
