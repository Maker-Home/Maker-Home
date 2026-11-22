<?php

declare(strict_types=1);

namespace App\Support\Admin\Lists;

use App\ApiClient\ListNeighbors;
use App\ApiClient\Refusal;

/**
 * The read beside a list that answers a record's neighbors in it (docs/design.md ADM-1, API-5), such as
 * readPersonNeighbors: given the list's query, as its reader kept it, it asks the API with the same
 * filters and order, and no cursor.
 */
interface NeighborsRead
{
    /**
     * The record's neighbors, place and total in the list as the query filters and orders it.
     *
     * @param  string  $recordId  The record's id, from its page's path.
     * @param  ListQuery  $query  The list's query, as its reader kept it.
     * @return ListNeighbors|Refusal|null Null where the query holds a filter the read does not take, so
     *                                    the record's page offers Back alone.
     */
    public function neighbors(string $recordId, ListQuery $query): ListNeighbors|Refusal|null;
}
