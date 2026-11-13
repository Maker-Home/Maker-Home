<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Queues;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Queues\Queue;
use App\Http\Resources\Queues\QueueList;
use App\Services\Queues\QueueItems;
use App\Services\Queues\QueueSettings;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Queues\QueueInPath;
use App\Support\Refusal;

/**
 * List the caller's queues, with a count on each (docs/design.md QUE-1, D155): the home of a role. A
 * queue is listed when the permission function says the caller reaches it, which it does through a role
 * the queue is given to; any other queue is left out, as though it did not exist. The queues are in the
 * catalogue's order, a page at a time.
 */
final readonly class ListQueues
{
    /**
     * @param  QueueSettings  $settings  The queues.
     * @param  QueueItems  $items  Counts each queue's items.
     * @param  PermissionAnswer  $permissions  Says which queues the caller reaches.
     */
    public function __construct(
        private QueueSettings $settings,
        private QueueItems $items,
        private PermissionAnswer $permissions,
    ) {}

    /**
     * One page of the queues.
     *
     * @param  PagedListRequest  $request  The page.
     * @return QueueList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): QueueList|Refusal
    {
        $caller = Caller::of($request);
        $queues = array_values(array_filter(
            $this->settings->all(),
            fn (QueueInPath $queue): bool => $this->permissions->forRecord($caller, Permission::SystemQueueWork, $queue) === true,
        ));
        $page = $request->page();
        $start = 0;
        if ($page->cursor !== null) {
            $start = $this->startAfter($queues, $page->cursor);
            if ($start === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        $shown = array_slice($queues, $start, $page->limit);
        $next = $start + count($shown) < count($queues) && $shown !== [] ? $shown[count($shown) - 1]->declaration->key->value : null;

        return new QueueList(
            array_map(fn (QueueInPath $queue): Queue => Queue::of($queue, $this->items->count($queue)), $shown),
            $next,
        );
    }

    /**
     * Where the page after a cursor starts: the cursor is the key of the last queue of the page before.
     *
     * @param  list<QueueInPath>  $queues  The queues listed.
     * @param  string  $cursor  The cursor sent.
     * @return ?int The index of the first queue of the page; null for a cursor this list did not give.
     */
    private function startAfter(array $queues, string $cursor): ?int
    {
        foreach ($queues as $index => $queue) {
            if ($queue->declaration->key->value === $cursor) {
                return $index + 1;
            }
        }

        return null;
    }
}
