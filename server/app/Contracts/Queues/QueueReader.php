<?php

declare(strict_types=1);

namespace App\Contracts\Queues;

use App\Support\PublicId;
use App\Support\Queues\QueueDeclarations;
use App\Support\Queues\QueueFact;

/**
 * Reads the items of one queue as they are now (docs/design.md QUE-2, P6): the seam through which the
 * part that owns a queue's fact gives the queue its items ({@see QueueDeclarations}).
 *
 * An item is there because of a fact the owning part records, and is gone as soon as that fact changes:
 * nothing is stored to say an item is in a queue, and nobody ticks one off. A reader reads and never
 * writes, and gives each record once. The three reads agree: an item `find()` gives is one `items()`
 * gives, and `count()` is how many that is. `find()` reads the one record named, so what it costs does
 * not grow with the queue.
 */
interface QueueReader
{
    /**
     * Every item of the queue now, in any order.
     *
     * @return list<QueueFact>
     */
    public function items(): array;

    /**
     * How many items the queue has now.
     */
    public function count(): int;

    /**
     * The item about one record, while that record is in the queue.
     *
     * @param  PublicId  $recordId  The record's id, as an item gives it.
     * @return ?QueueFact Null when no item of the queue is about that record now.
     */
    public function find(PublicId $recordId): ?QueueFact;
}
