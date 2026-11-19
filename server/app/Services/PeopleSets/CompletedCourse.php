<?php

declare(strict_types=1);

namespace App\Services\PeopleSets;

use App\Contracts\PeopleSets\PeopleSet;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Registrations\CourseCompletionReader;
use Psr\Clock\ClockInterface;

/**
 * The people who completed one course (docs/design.md SLK-12, EVT-10): a person whose completion of a class
 * of it took effect, as the registrations part records it. The person registered is in it, never whoever
 * paid, and no guardian: the set says who completed, and it only grows. It is chosen with a course on record
 * that is not retired, and a course not on record holds nobody.
 */
final readonly class CompletedCourse implements PeopleSet
{
    /**
     * @param  CourseCompletionReader  $completions  Who completed a course by a moment.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(private CourseCompletionReader $completions, private ClockInterface $clock) {}

    /**
     * The set of a course's completers.
     */
    #[\Override]
    public function key(): PeopleSetKey
    {
        return PeopleSetKey::CompletedCourse;
    }

    /**
     * Whether the person's completion of a class of the course had taken effect by the moment.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $recordId  The course's public id.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function contains(Person $person, ?string $recordId, \DateTimeImmutable $at): bool
    {
        $course = $this->course($recordId);

        return $course !== null && $this->completions->completedBy($course->id, $at, [$person->id]) !== [];
    }

    /**
     * The set is chosen with a course that is on record and not retired.
     *
     * @param  ?string  $recordId  The course's public id.
     */
    #[\Override]
    public function choosable(?string $recordId): bool
    {
        $course = $this->course($recordId);

        return $course !== null && $course->retired_at === null;
    }

    /**
     * Everyone who completed the course by now, each once, in three statements however many.
     *
     * @param  ?string  $recordId  The course's public id.
     * @return list<Person>
     */
    #[\Override]
    public function people(?string $recordId): array
    {
        $course = $this->course($recordId);
        if ($course === null) {
            return [];
        }
        $keys = $this->completions->completedBy($course->id, \DateTimeImmutable::createFromInterface($this->clock->now()));
        if ($keys === []) {
            return [];
        }

        return array_values(Person::query()->whereKey($keys)->whereNull('merged_into_person_id')->orderBy('id')->get()->all());
    }

    /**
     * The names of the courses some ids name, in one statement.
     *
     * @param  list<string>  $recordIds  The courses' public ids.
     * @return array<string, string> The name, by the public id.
     */
    #[\Override]
    public function recordNames(array $recordIds): array
    {
        return $recordIds === [] ? [] : array_map(strval(...), Course::query()->whereIn('public_id', $recordIds)->pluck('name', 'public_id')->all());
    }

    /**
     * The course a set names, by its public id; null for one not on record.
     *
     * @param  ?string  $recordId  The course's public id.
     */
    private function course(?string $recordId): ?Course
    {
        return $recordId === null ? null : Course::query()->where('public_id', $recordId)->first();
    }
}
