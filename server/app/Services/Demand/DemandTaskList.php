<?php

declare(strict_types=1);

namespace App\Services\Demand;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Programs\Program;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;

/**
 * The events role's task list of class demand (docs/design.md EVT-20, REP-10, QUE-2, QUE-3): each program
 * not retired that needs a teacher or has unmet demand, as {@see Demand} decides it, about the
 * program and no person. It is worked out when asked, so an item leaves by itself once a class is coming,
 * the people who want the program fall below the threshold, or its last sessiones began with nobody left
 * waiting; nothing is stored to say it is in the task list.
 */
final readonly class DemandTaskList implements TaskListReader
{
    /**
     * @param  Demand  $demand  The programs that need a teacher or have unmet demand.
     */
    public function __construct(private Demand $demand) {}

    /**
     * Every program in the task list, by name.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return array_map(self::getTaskDetails(...), $this->demand->wanting());
    }

    /**
     * How many programs are in the task list.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->demand->wanting());
    }

    /**
     * One program, while it is in the task list.
     *
     * @param  PublicId  $recordId  The program's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        $found = $this->demand->wanting($recordId->value);

        return $found === [] ? null : self::getTaskDetails($found[0]);
    }

    /**
     * The item of one program.
     *
     * @param  array{program: Program, since: \DateTimeImmutable}  $wanting  The program and since when.
     */
    private static function getTaskDetails(array $wanting): TaskDetails
    {
        return new TaskDetails(TaskRecordType::Program, $wanting['program']->publicId(), null, $wanting['since']);
    }
}
