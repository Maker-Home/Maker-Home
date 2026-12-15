<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionPurchases;

use App\Http\Requests\SessionPurchases\ListSessionPurchasesRequest;
use App\Http\Resources\Purchases\Purchase;
use App\Http\Resources\Purchases\PurchaseList;
use App\Models\Sessions\Session;
use App\Services\Registrations\SessionHolds;
use App\Support\Refusal;

/**
 * List the purchases of seats at a session, for admins (docs/design.md EVT-6, SEC-13): the open ones, which
 * hold seats now, unless another state is asked, newest first. Each is the purchase as its read answers
 * it: its seats, since and until when, and whether it is being paid. It names nobody.
 */
final readonly class ListSessionPurchases
{
    /**
     * @param  SessionHolds  $holds  The purchases of the session.
     */
    public function __construct(private SessionHolds $holds) {}

    /**
     * One page of the purchases.
     *
     * @param  ListSessionPurchasesRequest  $request  The state and the page.
     * @param  Session  $sessionId  The session the path named.
     * @return PurchaseList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListSessionPurchasesRequest $request, Session $sessionId): PurchaseList|Refusal
    {
        $page = $this->holds->page($sessionId, $request->state(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new PurchaseList(array_map(Purchase::of(...), $page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
