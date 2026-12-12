<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Contracts\Tasks\TaskListReader;
use App\Support\PublicId;

/**
 * The tasks of one task list that more than one part gives it (docs/design.md QUE-2, QUE-3): every task of
 * each reader, in the order the readers were added. Each reads records of its own, so a record is the task
 * of one reader at most.
 */
final readonly class JoinedTaskListReader implements TaskListReader
{
    /**
     * @param  list<TaskListReader>  $readers  The readers, in the order they were added.
     */
    public function __construct(private array $readers) {}

    /**
     * Every task of every reader.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        $items = [];
        foreach ($this->readers as $reader) {
            array_push($items, ...$reader->list());
        }

        return $items;
    }

    /**
     * How many tasks the readers have together.
     */
    #[\Override]
    public function count(): int
    {
        return array_sum(array_map(static fn (TaskListReader $reader): int => $reader->count(), $this->readers));
    }

    /**
     * The task about one record, from the reader whose record it is.
     *
     * @param  PublicId  $recordId  The record's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        foreach ($this->readers as $reader) {
            $detail = $reader->find($recordId);
            if ($detail !== null) {
                return $detail;
            }
        }

        return null;
    }
}
