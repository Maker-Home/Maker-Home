<?php

declare(strict_types=1);

namespace Tests\Support\Tasks;

use App\Contracts\Tasks\TaskListReader;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;

/**
 * A task list reader for tests: it answers the facts it was given, and counts how often its items were asked
 * for.
 */
final class ListedDetails implements TaskListReader
{
    /** How many times its items were asked for. */
    public int $asked = 0;

    /**
     * @param  list<TaskDetails>  $facts  The items it answers.
     */
    public function __construct(public array $facts) {}

    /**
     * The items it was given.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        $this->asked++;

        return $this->facts;
    }

    /**
     * How many items it was given.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->facts);
    }

    /**
     * The item it was given about one record.
     *
     * @param  PublicId  $recordId  The record's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        foreach ($this->facts as $fact) {
            if ($fact->recordId->value === $recordId->value) {
                return $fact;
            }
        }

        return null;
    }
}
