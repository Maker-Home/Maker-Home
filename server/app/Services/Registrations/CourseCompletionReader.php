<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use App\Models\Events\Event;
use App\Models\Registrations\Registration;
use Carbon\CarbonImmutable;

/**
 * Who completed a course (docs/design.md EVT-10, SLK-12): a person a registration of whose, for a class of
 * the course, had its completion take effect by a moment, at the submission of its attendance or by an
 * admin's mark after it, and is marked completed now. That moment is set once and never cleared, so a
 * completion is announced once; clearing the mark takes the person off, and marking it again puts them
 * back from the moment it first took effect. It reads and never writes.
 */
final readonly class CourseCompletionReader
{
    /** How a moment is written to compare with a completion's, to the microsecond and with its zone. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /**
     * The row keys of the people whose completion of a class of the course took effect at or before the
     * moment and whose mark of completion stands now, each once, the lowest first, in one statement.
     *
     * @param  int  $courseKey  The course's row key.
     * @param  \DateTimeImmutable  $at  The moment.
     * @param  ?list<int>  $personKeys  Only among these people; null for everyone.
     * @return list<int>
     */
    public function completedBy(int $courseKey, \DateTimeImmutable $at, ?array $personKeys = null): array
    {
        if ($personKeys === []) {
            return [];
        }
        $query = Registration::query()
            ->whereIn('event_id', Event::query()->select('id')->where('course_id', $courseKey))
            ->where('completion_took_effect_at', '<=', CarbonImmutable::instance($at)->utc()->format(self::MOMENT_FORMAT))
            ->whereNotNull('completed_at');
        if ($personKeys !== null) {
            $query->whereIn('person_id', $personKeys);
        }

        return array_values(array_map(intval(...), $query->distinct()->orderBy('person_id')->pluck('person_id')->all()));
    }

    /**
     * Of some courses, those a person's completion of a class of took effect at or before the moment, with its
     * mark of completion standing now, as {@see completedBy()} reads one course's people, in one statement.
     *
     * @param  int  $personKey  The person's row key.
     * @param  list<int>  $courseKeys  The courses' row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int> The courses' row keys, each once, the lowest first.
     */
    public function coursesCompletedBy(int $personKey, array $courseKeys, \DateTimeImmutable $at): array
    {
        if ($courseKeys === []) {
            return [];
        }
        $query = Registration::query()->join('events', 'events.id', '=', 'event_registrations.event_id')
            ->whereIn('events.course_id', $courseKeys)
            ->where('event_registrations.person_id', $personKey)
            ->where('event_registrations.completion_took_effect_at', '<=', CarbonImmutable::instance($at)->utc()->format(self::MOMENT_FORMAT))
            ->whereNotNull('event_registrations.completed_at');

        return array_values(array_map(intval(...), $query->distinct()->orderBy('events.course_id')->pluck('events.course_id')->all()));
    }
}
