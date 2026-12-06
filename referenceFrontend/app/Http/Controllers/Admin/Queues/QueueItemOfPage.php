<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\ApiClient;
use App\ApiClient\QueueItem;
use App\ApiClient\QueueItemSort;
use App\ApiClient\QueueKey;
use App\ApiClient\Refusal;
use App\Support\Admin\Lists\ListDeclaration;

/**
 * One item of a queue as the page of its list that it was shown on gives it (docs/design.md QUE-2,
 * listQueueItems): an item has no read of one, so a page opened from a row, its notes or Assign to…, is
 * given the list's assignee, order and cursor and asks for that page again, one call, and finds the item on
 * it. An item no longer on that page is not found.
 */
final readonly class QueueItemOfPage
{
    /**
     * @param  ApiClient  $api  The API.
     */
    public function __construct(private ApiClient $api) {}

    /**
     * The item.
     *
     * @param  QueueKey  $queue  Its queue.
     * @param  string  $itemId  Its id.
     * @param  array<string, string>  $kept  The list's assignee, order and cursor it was shown with ({@see QueueItemForm::kept()}).
     * @return QueueItem|Refusal|null The item; the API's refusal of the list; null where the page no longer holds it.
     */
    public function find(QueueKey $queue, string $itemId, array $kept): QueueItem|Refusal|null
    {
        $page = $this->api->listQueueItems(
            $queue,
            $kept[QueueItemsList::ASSIGNEE] ?? null,
            QueueItemSort::tryFrom($kept[ListDeclaration::SORT] ?? ''),
            $kept[ListDeclaration::CURSOR] ?? null,
        );
        if ($page instanceof Refusal) {
            return $page;
        }
        foreach ($page->items as $item) {
            if ($item->id === $itemId) {
                return $item;
            }
        }

        return null;
    }
}
