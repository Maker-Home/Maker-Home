<?php

declare(strict_types=1);

namespace App\Services\TeachingOffers;

use App\Models\Courses\Course;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Services\ClassDemand\ClassDemand;
use App\Services\ClassRequests\ClassRequestReader;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The one place where it is worked out whether a course or a class needs a teacher (docs/design.md EVT-18,
 * W-51, P6), so an offer, the lists' filters, the queue and the job that announces it all ask the same
 * rule, and nothing of it is stored.
 *
 * A course needs a teacher while it is not retired, the people who want it are at or over the threshold
 * and no class of it is coming, as {@see ClassDemand} decides it. A class needs a teacher while it is a
 * coming class of a course, as {@see ClassRequestReader::comingClasses()} decides it, and nobody is named
 * to teach it.
 */
final readonly class TeacherNeeds
{
    /**
     * @param  ClassDemand  $demand  Whether a course needs a teacher.
     * @param  ClassRequestReader  $classes  The coming classes.
     */
    public function __construct(
        private ClassDemand $demand,
        private ClassRequestReader $classes,
    ) {}

    /**
     * Whether a course needs a teacher now.
     *
     * @param  Course  $course  The course.
     */
    public function courseNeedsOne(Course $course): bool
    {
        return $course->retired_at === null && ($this->demand->of([$course])[$course->id] ?? null)?->needsTeacher === true;
    }

    /**
     * The courses that need a teacher, by name, with since when.
     *
     * @param  ?string  $publicId  Only the course of this id; null for every one.
     * @return list<array{course: Course, since: \DateTimeImmutable}>
     */
    public function courses(?string $publicId = null): array
    {
        return $this->demand->needingTeacher($publicId);
    }

    /**
     * Whether a class needs a teacher now.
     *
     * @param  Event  $event  The class.
     */
    public function classNeedsOne(Event $event): bool
    {
        return $this->classes()->where('events.id', $event->id)->exists();
    }

    /**
     * The classes that need a teacher, as a query a list can also narrow by.
     *
     * @return Builder<Event>
     */
    public function classes(): Builder
    {
        return $this->classes->comingClasses()->whereNotExists(static function (QueryBuilder $named): void {
            $named->selectRaw('1')->from('event_instructors')->whereColumn('event_instructors.event_id', 'events.id');
        });
    }

    /**
     * Narrow a query of events to the classes that need a teacher, or to the events that do not, in the
     * query itself so that its pages stay whole.
     *
     * @param  QueryBuilder  $events  A query over `events`.
     * @param  bool  $needsTeacher  Only those that need one, or only those that do not.
     */
    public function narrowEvents(QueryBuilder $events, bool $needsTeacher): void
    {
        $needing = $this->classes()->select('events.id')->toBase();
        $needsTeacher ? $events->whereIn('events.id', $needing) : $events->whereNotIn('events.id', $needing);
    }

    /**
     * When the first meeting of a class starts; null for one with no meeting.
     *
     * @param  Event  $event  The class.
     */
    public function firstStart(Event $event): ?\DateTimeImmutable
    {
        $first = EventMeeting::query()->where('event_id', $event->id)->min('starts_at');

        return is_string($first) ? new \DateTimeImmutable($first) : null;
    }
}
