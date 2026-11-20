<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\HookAnnouncer;
use App\Enums\Catalogue\HookName;
use App\Models\Courses\Course;
use App\Models\Events\Event;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder as QueryBuilder;
use Psr\Clock\ClockInterface;

/**
 * Announces a change of what a course's classes show of it (docs/design.md EVT-1, EVT-13, EVT-38): its
 * name, its description or its picture, which every class of it shows as its own. Each class of the course
 * that is published, not canceled and has a meeting yet to end is announced `event.changed` once, naming
 * the fields as an event's change names them (`title`, `description`, `picture`), so each place it is
 * posted takes the change as it takes any change of the event. A class that is over or canceled, and a
 * draft, is announced nothing. A change of these is no move, so nobody registered is told. It is called
 * inside the change, so a change undone announces nothing.
 */
final readonly class CourseClassChanges
{
    /** What a change of the course's name is named, as an event's title is. */
    public const string TITLE = 'title';

    /** What a change of the course's description is named. */
    public const string DESCRIPTION = 'description';

    /** What a change of the course's picture is named. */
    public const string PICTURE = 'picture';

    /**
     * @param  HookAnnouncer  $hooks  Announces each class's change.
     * @param  ClockInterface  $clock  Which meetings are yet to end.
     */
    public function __construct(
        private HookAnnouncer $hooks,
        private ClockInterface $clock,
    ) {}

    /**
     * Announce a change of a course to each of its classes that still shows it.
     *
     * @param  Course  $course  The course.
     * @param  list<string>  $fields  The fields changed; none announces nothing.
     */
    public function announce(Course $course, array $fields): void
    {
        if ($fields === []) {
            return;
        }
        $now = CarbonImmutable::instance($this->clock->now())->format('Y-m-d H:i:s.uP');
        $classes = Event::query()->where('course_id', $course->id)->whereNotNull('published_at')->whereNull('canceled_at')
            ->whereExists(static fn (QueryBuilder $meetings): QueryBuilder => $meetings->from('event_meetings')->whereColumn('event_meetings.event_id', 'events.id')->where('event_meetings.ends_at', '>', $now))
            ->orderBy('id')->pluck('public_id');
        foreach ($classes as $publicId) {
            $this->hooks->announce(HookName::EventChanged, ['eventId' => (string) $publicId], $fields);
        }
    }
}
