<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\ApiClient\ApiPool;
use App\ApiClient\ListNeighbors;
use App\ApiClient\PendingCall;

/**
 * The read beside a list that answers a record's neighbors in it (ADM-1, API-5), such as
 * readPersonNeighbors: given the list's query, as its reader kept it, it asks the API with the same
 * filters and order, and no cursor. The read is added to the request's pool ({@see ApiPool}),
 * so a page sends it with its other reads, and its answer is sent for when it is asked, where the pool has not
 * sent it already.
 */
interface NeighborsRead
{
    /**
     * Ask for the record's neighbors, place and total in the list as the query filters and orders it,
     * in the request's pool. It sends nothing.
     *
     * @param  string  $recordId  The record's id, from its page's path.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return ?PendingCall<ListNeighbors> Null where the query holds a filter the read does not take, so
     *                                     the record's page offers Back alone.
     */
    public function askNeighbors(string $recordId, ListQuery $query): ?PendingCall;
}
