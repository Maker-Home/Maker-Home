<?php

declare(strict_types=1);

namespace App\Contracts\Queues;

use App\Support\Api\CursorPager;
use App\Support\Queues\QueueFact;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * A queue reader that can read one page of its items in the database (docs/design.md QUE-2; the API's
 * rule that every list has a limit on what one call costs): what one page costs then does not grow with
 * the queue. A reader whose fact is decided in PHP, person by person, cannot, and reads whole.
 *
 * It gives the query of its items in the order every queue's list is in: the moment the fact began, then
 * the record's id, compared byte by byte. The shared pager pages it ({@see CursorPager::page()}).
 * Each order expression is selected under a name, and the query ordered by those names, so the pager can
 * compare a row with the cursor.
 */
interface PagedQueueReader extends QueueReader
{
    /**
     * The query of the queue's items, in the order of the queue's list.
     *
     * @return EloquentBuilder<covariant Model>|QueryBuilder
     */
    public function ordered(): EloquentBuilder|QueryBuilder;

    /**
     * The items of rows the query read, in their order.
     *
     * @param  list<object>  $rows  The rows.
     * @return list<QueueFact>
     */
    public function factsOf(array $rows): array;
}
