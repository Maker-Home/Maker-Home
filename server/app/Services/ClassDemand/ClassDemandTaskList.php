<?php

declare(strict_types=1);

namespace App\Services\ClassDemand;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Courses\Course;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;

/**
 * The events role's task list of class demand (docs/design.md EVT-20, REP-10, QUE-2, QUE-3): each course
 * not retired that needs a teacher or is not meeting demand, as {@see ClassDemand} decides it, about the
 * course and no person. It is worked out when asked, so an item leaves by itself once a class is coming,
 * the people who want the course fall below the threshold, or its last classes began with nobody left
 * waiting; nothing is stored to say it is in the task list.
 */
final readonly class ClassDemandTaskList implements TaskListReader
{
    /**
     * @param  ClassDemand  $demand  The courses that need a teacher or are not meeting demand.
     */
    public function __construct(private ClassDemand $demand) {}

    /**
     * Every course in the task list, by name.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        return array_map(self::getTaskDetails(...), $this->demand->wanting());
    }

    /**
     * How many courses are in the task list.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->demand->wanting());
    }

    /**
     * One course, while it is in the task list.
     *
     * @param  PublicId  $recordId  The course's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        $found = $this->demand->wanting($recordId->value);

        return $found === [] ? null : self::getTaskDetails($found[0]);
    }

    /**
     * The item of one course.
     *
     * @param  array{course: Course, since: \DateTimeImmutable}  $wanting  The course and since when.
     */
    private static function getTaskDetails(array $wanting): TaskDetails
    {
        return new TaskDetails(TaskRecordType::Course, $wanting['course']->publicId(), null, $wanting['since']);
    }
}
