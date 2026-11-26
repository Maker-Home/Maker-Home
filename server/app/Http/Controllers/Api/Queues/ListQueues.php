<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Queues;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\QueueKey;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Queues\QueueList;
use App\Http\Resources\Queues\QueueSummary;
use App\Services\Queues\NamesShown;
use App\Services\Queues\QueueItems;
use App\Services\Queues\QueueSettings;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\StandardRefusals;
use App\Support\Queues\QueueInPath;
use App\Support\Refusal;

/**
 * List the caller's queues, with a count on each and when its oldest item began (docs/design.md QUE-1,
 * QUE-3, D155, R106): the home of a role, which draws a card for each queue that holds something. A queue
 * is listed when the permission function says the caller reaches it, which it does through a role the queue
 * is given to; any other queue is left out, as though it did not exist. Each count, and the oldest, is of
 * the items the caller is given. A worker's list carries neither a queue's roles nor where it posts, which
 * a manager reads with readQueue. The queues are in the catalogue's order, a page at a time; the cursor is
 * the last queue's key, so a page goes on from that key's place in the catalogue even when the caller no
 * longer reaches that queue.
 */
final readonly class ListQueues
{
    /**
     * @param  QueueSettings  $settings  The queues.
     * @param  QueueItems  $items  Counts each queue's items and finds the oldest.
     * @param  PermissionAnswer  $permissions  Says which queues the caller reaches.
     * @param  NamesShown  $shown  Which items the caller is given.
     */
    public function __construct(
        private QueueSettings $settings,
        private QueueItems $items,
        private PermissionAnswer $permissions,
        private NamesShown $shown,
    ) {}

    /**
     * One page of the queues.
     *
     * @param  PagedListRequest  $request  The page.
     * @return QueueList|Refusal A refusal with code `malformed` for a cursor that is not a queue's key.
     */
    public function __invoke(PagedListRequest $request): QueueList|Refusal
    {
        $caller = Caller::of($request);
        $queues = array_values(array_filter(
            $this->settings->all(),
            fn (QueueInPath $queue): bool => $this->permissions->forRecord($caller, Permission::SystemQueueItemMineView, $queue) === true,
        ));
        $page = $request->page();
        $start = 0;
        if ($page->cursor !== null) {
            $start = self::startAfter($queues, $page->cursor);
            if ($start === null) {
                return StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
            }
        }
        $shown = array_slice($queues, $start, $page->limit);
        $next = $start + count($shown) < count($queues) && $shown !== [] ? $shown[count($shown) - 1]->declaration->key->value : null;

        $counted = Page::counted($shown, $next, $page, count($queues));

        return new QueueList(
            array_map(fn (QueueInPath $queue): QueueSummary => QueueSummary::of($queue, $this->items->summary($queue, $this->shown->itemsGiven($caller, $queue->declaration->key))), $shown),
            $next,
            $counted->totalSize,
            $counted->totalSizeIsMore,
        );
    }

    /**
     * Where the page after a cursor starts: the cursor is the key of the last queue of the page before,
     * and the page starts at the first queue listed that comes after that key in the catalogue.
     *
     * @param  list<QueueInPath>  $queues  The queues listed, in the catalogue's order.
     * @param  string  $cursor  The cursor sent.
     * @return ?int The index of the first queue of the page; null for a cursor that is not a queue's key.
     */
    private static function startAfter(array $queues, string $cursor): ?int
    {
        $key = QueueKey::tryFrom($cursor);
        if ($key === null) {
            return null;
        }
        $order = array_flip(array_map(static fn (QueueKey $queue): string => $queue->value, QueueKey::cases()));
        foreach ($queues as $index => $queue) {
            if ($order[$queue->declaration->key->value] > $order[$key->value]) {
                return $index;
            }
        }

        return count($queues);
    }
}
