<?php

declare(strict_types=1);

namespace App\Contracts\Queues;

use App\Support\Queues\QueueFact;

/**
 * A queue reader that can read one page of its items in the database (docs/design.md QUE-2; the API's
 * rule that every list has a limit on what one call costs): what one page costs then does not grow with
 * the queue. A reader whose fact is decided in PHP, person by person, cannot, and reads whole.
 *
 * The page is in the order every queue's list is in: the moment the fact began, then the record's id,
 * compared byte by byte, so a page read here goes on from where a page read whole would.
 */
interface PagedQueueReader extends QueueReader
{
    /**
     * The items after a place in the order, the oldest first.
     *
     * @param  ?array{0: string, 1: string}  $after  The place of the last item of the page before: when
     *                                               its fact began, in UTC to the microsecond as
     *                                               `Y-m-d\TH:i:s.u`, and its id; null for the first page.
     * @param  int  $limit  The most items to read.
     * @return list<QueueFact>
     */
    public function after(?array $after, int $limit): array;
}
