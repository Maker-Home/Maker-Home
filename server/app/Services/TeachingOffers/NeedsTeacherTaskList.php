<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Contracts\Tasks\TaskListReader;
use App\Enums\Tasks\TaskRecordType;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Support\PublicId;
use App\Support\Tasks\TaskDetails;

/**
 * The events role's task list of what needs a teacher (docs/design.md EVT-18, QUE-2, QUE-3): each course that
 * needs a teacher, by name, then each class that is coming with no instructor, by its first start, as
 * {@see TeacherNeeds} decides it, about the course or the class and no person. It is worked out when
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
        $items = array_map(self::getCourseDetails(...), $this->needs->courses());
        foreach ($this->needs->classes()->select('events.*')->orderBy('first_meetings.first_start')->orderBy('events.id')->get()->all() as $event) {
            $items[] = self::getClassDetails($event);
        }

        return $items;
    }

    /**
     * How many items are in the task list.
     */
    #[\Override]
    public function count(): int
    {
        return count($this->needs->courses()) + $this->needs->classes()->count();
    }

    /**
     * One course or one class, while it is in the task list.
     *
     * @param  PublicId  $recordId  The course's or the class's id.
     */
    #[\Override]
    public function find(PublicId $recordId): ?TaskDetails
    {
        $course = $this->needs->courses($recordId->value);
        if ($course !== []) {
            return self::getCourseDetails($course[0]);
        }
        $event = $this->needs->classes()->select('events.*')->where('events.public_id', $recordId->value)->first();

        return $event instanceof Event ? self::getClassDetails($event) : null;
    }

    /**
     * The item of one course.
     *
     * @param  array{course: Course, since: \DateTimeImmutable}  $needing  The course and since when.
     */
    private static function getCourseDetails(array $needing): TaskDetails
    {
        return new TaskDetails(TaskRecordType::Course, $needing['course']->publicId(), null, $needing['since']);
    }

    /**
     * The item of one class.
     *
     * @param  Event  $event  The class.
     */
    private static function getClassDetails(Event $event): TaskDetails
    {
        return new TaskDetails(TaskRecordType::Event, $event->publicId(), null, ($event->published_at ?? $event->created_at)->toDateTimeImmutable());
    }
}
