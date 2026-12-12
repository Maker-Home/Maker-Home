<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventPurchases;

use App\Http\Requests\EventPurchases\ListEventPurchasesRequest;
use App\Http\Resources\Purchases\Purchase;
use App\Http\Resources\Purchases\PurchaseList;
use App\Models\Events\Event;
use App\Services\Registrations\EventHolds;
use App\Support\Refusal;

/**
 * List the purchases of seats at an event, for admins (docs/design.md EVT-6, SEC-13): the open ones, which
 * hold seats now, unless another state is asked, newest first. Each is the purchase as its read answers
 * it: its seats, since and until when, and whether it is being paid. It names nobody.
 */
final readonly class ListEventPurchases
{
    /**
     * @param  EventHolds  $holds  The purchases of the event.
     */
    public function __construct(private EventHolds $holds) {}

    /**
     * One page of the purchases.
     *
     * @param  ListEventPurchasesRequest  $request  The state and the page.
     * @param  Event  $eventId  The event the path named.
     * @return PurchaseList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListEventPurchasesRequest $request, Event $eventId): PurchaseList|Refusal
    {
        $page = $this->holds->page($eventId, $request->state(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new PurchaseList(array_map(Purchase::of(...), $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
