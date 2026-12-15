<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;

/**
 * The events role's task list of what needs a teacher (docs/design.md EVT-18, QUE-2, QUE-3): each program that
 * needs a teacher, by name, then each class that is coming with no instructor, by its first start, as
 * {@see TeacherNeeds} decides it, about the program or the class and no person. It is worked out when
 * asked, so an item leaves by itself once a class is coming or is given an instructor; nothing is stored
 * to say it is in the task list. A class's item holds since it was published.
 */
final readonly class NeedsTeacherTaskList implements TaskListReader
{
    /**
     * @param  TeacherNeeds  $needs  What needs a teacher.
     */
    public function __construct(private TeacherNeeds $needs) {}

    /**
     * Every item in the task list.
     *
     * @return list<TaskDetails>
     */
    #[\Override]
    public function list(): array
    {
        $items = array_map(self::getProgramDetails(...), $this->needs->programs());
        foreach ($this->needs->classes()->select('sessions.*')->orderBy('sessions.starts_at')->orderBy('sessions.id')->get()->all() as $session) {
            $items[] = self::getClassDetails($session);
        }

        return $items;
    }

    /**
     * How many items are in the task list.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->needs->programs()) + $this->needs->classes()->count();
    }

    /**
     * One program or one class, while it is in the task list.
     *
     * @param  PublicId  $recordId  The program's or the session's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        $program = $this->needs->programs($recordId->value);
        if ($program !== []) {
            return self::getProgramDetails($program[0]);
        }
        $session = $this->needs->classes()->select('sessions.*')->where('sessions.public_id', $recordId->value)->first();

        return $session instanceof Session ? self::getClassDetails($session) : null;
    }

    /**
     * The item of one program.
     *
     * @param  array{program: Program, since: \DateTimeImmutable}  $needing  The program and since when.
     */
    private static function getProgramDetails(array $needing): TaskDetails
    {
        return new TaskDetails(TaskRecordType::Program, $needing['program']->publicId(), null, $needing['since']);
    }

    /**
     * The item of one class.
     *
     * @param  Session  $session  The class.
     */
    private static function getClassDetails(Session $session): TaskDetails
    {
        return new TaskDetails(TaskRecordType::Event, $session->publicId(), null, ($session->published_at ?? $session->created_at)->toDateTimeImmutable());
    }
}
