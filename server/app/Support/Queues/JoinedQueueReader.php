<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Contracts\Queues\QueueReader;
use App\Support\PublicId;

/**
 * The items of one queue that more than one part gives it (docs/design.md QUE-2, QUE-3): every item of
 * each reader, in the order the readers were added. Each reads records of its own, so a record is the item
 * of one reader at most.
 */
final readonly class JoinedQueueReader implements QueueReader
{
    /**
     * @param  list<QueueReader>  $readers  The readers, in the order they were added.
     */
    public function __construct(private array $readers) {}

    /**
     * Every item of every reader.
     *
     * @return list<QueueFact>
     */
    #[\Override]
    public function items(): array
    {
        $items = [];
        foreach ($this->readers as $reader) {
            array_push($items, ...$reader->items());
        }

        return $items;
    }

    /**
     * How many items the readers have together.
     */
    #[\Override]
    public function count(): int
    {
        return array_sum(array_map(static fn (QueueReader $reader): int => $reader->count(), $this->readers));
    }

    /**
     * The item about one record, from the reader whose record it is.
     *
     * @param  PublicId  $recordId  The record's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?QueueFact
    {
        foreach ($this->readers as $reader) {
            $fact = $reader->find($recordId);
            if ($fact !== null) {
                return $fact;
            }
        }

        return null;
    }
}
