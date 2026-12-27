<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Broadcasts;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Reference;
use App\Models\Broadcasts\Broadcast;
use App\Services\Broadcasts\BroadcastMailingListsInclude;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the mailing lists a broadcast goes to (MSG-4), in the order they were chosen, each a reference. The
 * broadcast's read gives the first page as an include, and an admin's page of the broadcast, its form and its send
 * go on from its cursor, the form to draw every list chosen.
 */
final readonly class ListBroadcastMailingLists
{
    /**
     * @param  BroadcastMailingListsInclude  $mailingLists  The mailing lists, paged as the broadcast's include pages them.
     */
    public function __construct(private BroadcastMailingListsInclude $mailingLists) {}

    /**
     * One page of the mailing lists.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Broadcast  $broadcastId  The broadcast the path named.
     * @return Page<Reference>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Broadcast $broadcastId): Page|Refusal
    {
        return $this->mailingLists->page($broadcastId, $request->page());
    }
}
