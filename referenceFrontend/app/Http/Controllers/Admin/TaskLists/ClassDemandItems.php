<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\TaskLists;

use App\ApiClient\ApiPool;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\Course;
use App\ApiClient\Task;
use App\ApiClient\TaskListKey;
use App\Support\Portal\OnItsWayWords;

/**
 * What a task of the task lists of class demand says (docs/design.md QUE-3, EVT-18, EVT-20, EVT-41): a
 * course not meeting demand, or one that needs a teacher, by its name; a class that needs a teacher by its
 * title and first day, "Router Table, Saturday, March 14."; an open offer to teach by what it is for,
 * "Offer to teach: Router Table, Saturday, March 14." for a class, "Offer to teach: Woodshop basics" for a
 * course; and an open instructor application by its course, "Instructor application: Woodshop basics".
 * Each leads where {@see RecordLinks} says. A task names only its record, so each course and each class
 * is read once (`readCourse`, `readEvent`); where it cannot be read, a course's task says nothing more,
 * and an offer for a class names its course.
 */
final readonly class ClassDemandItems
{
    /** The task lists whose tasks are said here. */
    private const array TASK_LISTS = [TaskListKey::ClassDemand, TaskListKey::NeedsTeacher, TaskListKey::TeachingOffers, TaskListKey::InstructorApplications];

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RecordLinks  $links  Where each task leads.
     */
    public function __construct(
        private ApiPool $pool,
        private RecordLinks $links,
    ) {}

    /**
     * What each task of those task lists says, and where it leads.
     *
     * @param  list<Task>  $items  The page's tasks.
     * @return array<string, array{line: ?string, link: ?array{label: string, address: string}}> By the task's id, for the tasks of those task lists alone.
     */
    public function of(array $items): array
    {
        $shown = [];
        $events = [];
        foreach ($items as $item) {
            if (! in_array($item->taskListKey, self::TASK_LISTS, true)) {
                continue;
            }
            $type = $item->record->type instanceof \BackedEnum ? (string) $item->record->type->value : $item->record->type;
            $line = null;
            if ($item->instructorApplication !== null) {
                $line = 'Instructor application: '.$item->instructorApplication->courseName;
            } elseif ($item->teachingOffer !== null) {
                $eventId = $item->teachingOffer->eventId;
                $event = $eventId === null ? null : ($events[$eventId] ??= $this->event($eventId));
                $line = 'Offer to teach: '.($event instanceof CalendarEvent ? self::classLine($event) : $item->teachingOffer->courseName);
            } elseif ($type === 'course') {
                $course = $this->pool->readCourse($item->record->id)->answer();
                $line = $course instanceof Course ? $course->name : null;
            } elseif ($type === 'event') {
                $event = $events[$item->record->id] ??= $this->event($item->record->id);
                $line = $event instanceof CalendarEvent ? self::classLine($event).'.' : null;
            }
            $shown[$item->id] = ['line' => $line, 'link' => $this->links->for($item)];
        }

        return $shown;
    }

    /**
     * A class, read by itself; false where it cannot be read.
     *
     * @param  string  $eventId  The class.
     */
    private function event(string $eventId): CalendarEvent|false
    {
        $read = $this->pool->readEvent($eventId)->answer();

        return $read instanceof CalendarEvent ? $read : false;
    }

    /**
     * A class by its title and its first day.
     *
     * @param  CalendarEvent  $event  The class.
     */
    private static function classLine(CalendarEvent $event): string
    {
        $days = array_map(static fn (CalendarMeeting $meeting): string => $meeting->day, $event->meetings);
        sort($days);

        return $event->title.($days === [] ? '' : ', '.OnItsWayWords::day($days[0]));
    }
}
