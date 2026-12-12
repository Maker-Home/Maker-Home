<?php

declare(strict_types=1);

namespace App\Services\PeopleSets;

use App\Contracts\PeopleSets\PeopleSetGrowth;
use App\Contracts\PeopleSets\PeopleSetOfRecords;
use App\Enums\PeopleSets\PeopleSetKey;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Services\Certifications\CertificationHoldings;
use App\Services\Certifications\CourseChannelRemovalColumn;
use App\Services\Courses\CourseInstructorCheck;
use App\Services\Registrations\CourseCompletionReader;
use Psr\Clock\ClockInterface;

/**
 * The people who completed one course (docs/design.md SLK-12, EVT-10, MSG-3): a person whose completion of a
 * class of it took effect and whose mark of completion stands, as the registrations part records it. The
 * person registered is in it, never whoever paid, and no guardian: the set says who completed. An admin who
 * clears the mark after the attendance was submitted takes the person off it, and a channel that follows the
 * set removes nobody for that, since nobody cleared is among those who left it. Where the course grants a
 * certification, not deleted, that says it removes people from the course's channel, a completer who held
 * one and whose holding no longer counts (CERT-6: expired, lapsed or revoked), as the certifications part
 * reads it by {@see CertificationHoldings::countingAt()}, leaves it, and comes back once a holding counts
 * again. A completer who never held it is not touched, and an instructor of the course now stays, whatever
 * their own holding. Only those who left are removed from a channel that follows the set. It is chosen with
 * a course on record that is not retired, and a course not on record holds nobody.
 */
final readonly class CompletedCourse implements PeopleSetGrowth, PeopleSetOfRecords
{
    /**
     * @param  CourseCompletionReader  $completions  Who completed a course by a moment.
     * @param  CertificationHoldings  $holdings  Whose holding of a certification counts at a moment.
     * @param  CourseInstructorCheck  $instructors  Who is on a course's list of instructors now.
     * @param  CourseChannelRemovalColumn  $removalColumn  Whether a certification says it removes people from its course's channel yet.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private CourseCompletionReader $completions,
        private CertificationHoldings $holdings,
        private CourseInstructorCheck $instructors,
        private CourseChannelRemovalColumn $removalColumn,
        private ClockInterface $clock,
    ) {}

    /**
     * The set of a course's completers.
     */
    #[\Override]
    public function key(): PeopleSetKey
    {
        return PeopleSetKey::CompletedCourse;
    }

    /**
     * Whether the person's completion of a class of the course had taken effect by the moment, with its
     * mark standing now, and they had not left the set then by a holding that stopped counting.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $recordId  The course's public id.
     * @param  \DateTimeImmutable  $at  The moment.
     */
    #[\Override]
    public function contains(Person $person, ?string $recordId, \DateTimeImmutable $at): bool
    {
        $course = $this->course($recordId);

        if ($course === null || $this->completions->completedBy($course->id, $at, [$person->id]) === []) {
            return false;
        }

        return $this->leftAmong($course, [$person->id], $at) === [];
    }

    /**
     * Which of some courses the person is in the set of completers of at the moment, as {@see contains()} answers
     * it for one: the courses read in one statement, those they completed in one more, and, where a certification of
     * one removes people, their holdings of those and the courses they teach in a fixed number more.
     *
     * @param  Person  $person  The person.
     * @param  list<string>  $recordIds  The courses' public ids.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<string>
     */
    #[\Override]
    public function listRecordsContaining(Person $person, array $recordIds, \DateTimeImmutable $at): array
    {
        $ids = $recordIds === [] ? [] : array_map(strval(...), Course::query()->whereIn('public_id', $recordIds)->pluck('public_id', 'id')->all());
        $completed = $this->completions->coursesCompletedBy($person->id, array_keys($ids), $at);
        $removing = $this->removing($completed);
        $records = $removing === [] ? [] : $this->holdings->recordsOf([$person->id], array_values(array_unique(array_merge(...array_values($removing)))))[$person->id] ?? [];
        $counting = $records === [] ? [] : $this->holdings->countingAt($records, $at);
        $listed = null;
        $holding = [];
        foreach ($completed as $courseKey) {
            $held = [];
            foreach ($records as $record) {
                if (in_array($record->holding->certification_id, $removing[$courseKey] ?? [], true)) {
                    foreach ($record->grants as $grant) {
                        if ($grant->granted_at->toDateTimeImmutable() <= $at) {
                            $held[] = $record->holding->certification_id;
                        }
                    }
                }
            }
            $left = array_diff(array_unique($held), $counting) !== [];
            if ($left) {
                $listed ??= $this->instructors->listCourses($person->id);
                $left = ! in_array($courseKey, $listed, true);
            }
            if (! $left) {
                $holding[] = $ids[$courseKey];
            }
        }

        return $holding;
    }

    /**
     * The set is chosen with a course that is on record and not retired.
     *
     * @param  ?string  $recordId  The course's public id.
     */
    #[\Override]
    public function isChoosable(?string $recordId): bool
    {
        $course = $this->course($recordId);

        return $course !== null && $course->retired_at === null;
    }

    /**
     * Everyone who completed the course by now and has not left the set, each once.
     *
     * @param  ?string  $recordId  The course's public id.
     * @return list<Person>
     */
    #[\Override]
    public function listPeople(?string $recordId): array
    {
        $course = $this->course($recordId);
        if ($course === null) {
            return [];
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());
        $keys = $this->completions->completedBy($course->id, $now);
        if ($keys === []) {
            return [];
        }
        $keys = array_values(array_diff($keys, $this->leftAmong($course, $keys, $now)));
        if ($keys === []) {
            return [];
        }

        return array_values(Person::query()->whereKey($keys)->whereNull('merged_into_person_id')->orderBy('id')->get()->all());
    }

    /**
     * The people who completed the course and have left the set now: they held a certification of it that
     * removes people, their holding no longer counts, and they are not an instructor of the course.
     *
     * @param  ?string  $recordId  The course's public id.
     * @return list<int> Their row keys, the lowest first.
     */
    #[\Override]
    public function listPeopleLeft(?string $recordId): array
    {
        $course = $this->course($recordId);
        if ($course === null) {
            return [];
        }
        $now = \DateTimeImmutable::createFromInterface($this->clock->now());

        return $this->leftAmong($course, $this->completions->completedBy($course->id, $now), $now);
    }

    /**
     * Whether the set of each course only grows: it does unless the course grants a certification, not
     * deleted, that removes people from its channel. A course not on record holds nobody, and so only grows.
     * In two statements.
     *
     * @param  list<string>  $recordIds  The courses' public ids.
     * @return array<string, bool> By the course's public id, each of those asked.
     */
    #[\Override]
    public function listGrowOnlyRecords(array $recordIds): array
    {
        $answers = array_fill_keys($recordIds, true);
        if ($recordIds === [] || ! $this->removalColumn->isThere()) {
            return $answers;
        }
        $courses = array_map(intval(...), Course::query()->whereIn('public_id', $recordIds)->pluck('id', 'public_id')->all());
        $removing = $this->removing(array_values($courses));
        foreach ($courses as $publicId => $key) {
            $answers[(string) $publicId] = ! isset($removing[$key]);
        }

        return $answers;
    }

    /**
     * The names of the courses some ids name, in one statement.
     *
     * @param  list<string>  $recordIds  The courses' public ids.
     * @return array<string, string> The name, by the public id.
     */
    #[\Override]
    public function getRecordNames(array $recordIds): array
    {
        return $recordIds === [] ? [] : array_map(strval(...), Course::query()->whereIn('public_id', $recordIds)->pluck('name', 'public_id')->all());
    }

    /**
     * The certifications, not deleted, that some courses grant and that remove people from the course's
     * channel, in one statement; none before the migration that lets a certification say so has run.
     *
     * @param  list<int>  $courseKeys  The courses' row keys.
     * @return array<int, list<int>> The certifications' row keys, by the course's row key; a course with none is left out.
     */
    private function removing(array $courseKeys): array
    {
        if ($courseKeys === [] || ! $this->removalColumn->isThere()) {
            return [];
        }
        $removing = [];
        foreach (Certification::query()->whereIn('course_id', $courseKeys)->where('removes_from_course_channel', true)->whereNull('retired_at')->orderBy('id')->get(['id', 'course_id']) as $certification) {
            $removing[(int) $certification->course_id][] = $certification->id;
        }

        return $removing;
    }

    /**
     * Of some people who completed a course, those who left the set at a moment: they had a grant of a
     * certification of the course that removes people by then, a holding of one of those no longer counted
     * then, and they are not on the course's list of instructors now.
     *
     * @param  Course  $course  The course.
     * @param  list<int>  $personKeys  The completers' row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<int> The row keys of those who left, the lowest first.
     */
    private function leftAmong(Course $course, array $personKeys, \DateTimeImmutable $at): array
    {
        $removing = $this->removing([$course->id])[$course->id] ?? [];
        if ($removing === [] || $personKeys === []) {
            return [];
        }
        $left = [];
        foreach ($this->holdings->recordsOf($personKeys, $removing) as $personKey => $records) {
            $held = [];
            foreach ($records as $record) {
                foreach ($record->grants as $grant) {
                    if ($grant->granted_at->toDateTimeImmutable() <= $at) {
                        $held[] = $record->holding->certification_id;
                    }
                }
            }
            if (array_diff(array_unique($held), $this->holdings->countingAt($records, $at)) !== []) {
                $left[] = $personKey;
            }
        }
        if ($left === []) {
            return [];
        }
        sort($left);

        return array_values(array_diff($left, $this->instructors->listInstructors($course->id, $left)));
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
