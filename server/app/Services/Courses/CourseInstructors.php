<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\Certifications\CertificationRepository;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * A course's list of instructors (docs/design.md CERT-11, EVT-11): the people who hold the certification
 * the course names for its teachers, current or due for renewal, worked out each time from their holdings
 * and kept in no list of its own (P6). Adding a person grants it by hand, and taking one off revokes it,
 * each through the certifications part's own grant and revocation ({@see CertificationRepository}), which asks
 * of the caller what granting and revoking ask.
 *
 * The certification is made with the first instructor added, named "Instructor: " and the course's name,
 * and is an ordinary certification from then on. The course's row is taken for update before it is read,
 * so two additions at once take turns and the certification is made once. A person taken off the list
 * stays on the classes they are named on. A retired course takes nobody new, and a person is still taken
 * off it. Who is on the list is answered to the events part by {@see CourseInstructorCheck}.
 *
 * Of the people on the list, those chosen are active for the course ({@see CourseActiveInstructors}): a
 * person added is active at once, one taken off is active no more, and in between the instructor or an
 * admin marks them active or not active.
 */
final readonly class CourseInstructors
{
    /** Why a person's holding ends when they are taken off the list. */
    public const string REMOVED_REASON = "Taken off the course's instructors";

    /** What the name of the certification of a course's teachers starts with. */
    private const string NAME_START = 'Instructor: ';

    /** The longest name a certification has. */
    private const int NAME_MAX = 100;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each change runs in. Its default connection is asked at each call.
     * @param  CertificationRepository  $grants  Defines, grants and revokes the certification, and says who holds it.
     * @param  CourseActiveInstructors  $active  Who on the list is active for the course.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private CertificationRepository $grants,
        private CourseActiveInstructors $active,
    ) {}

    /**
     * One page of a course's instructors, by name, of those a caller may be shown: the others are left
     * out before the page is cut, so neither a count nor an empty page tells of them.
     *
     * @param  Course  $course  The course.
     * @param  PageRequest  $page  The page asked for.
     * @param  \Closure(list<Person>): list<Person>  $shown  Of every instructor, those the page may show.
     * @return Page<Person>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(Course $course, PageRequest $page, \Closure $shown): Page|Refusal
    {
        if ($course->instructor_certification_id === null) {
            return $page->cursor === null ? Page::empty($page) : StandardRefusals::invalidArgument(['cursor' => 'This is not a cursor this list gave out.']);
        }

        return $this->grants->listHoldersPage($course->instructor_certification_id, $page, $shown);
    }

    /**
     * How many instructors each of some courses has of those a caller may be shown, as the page of them
     * would give them over every page, so the number tells of nobody left out (CERT-11): the holders of
     * every course's certification for its teachers are read in one statement, and asked about together.
     *
     * @param  list<Course>  $courses  The courses.
     * @param  \Closure(list<Person>): list<Person>  $shown  Of some people, those the caller may be shown.
     * @return array<int, int> By the courses' row keys; 0 for a course with none.
     */
    public function countsOf(array $courses, \Closure $shown): array
    {
        $certifications = [];
        foreach ($courses as $course) {
            if ($course->instructor_certification_id !== null) {
                $certifications[] = $course->instructor_certification_id;
            }
        }
        $holders = $this->grants->listHoldersByCertification($certifications);
        $everyone = [];
        foreach ($holders as $people) {
            foreach ($people as $person) {
                $everyone[$person->id] = $person;
            }
        }
        $kept = array_map(static fn (Person $person): int => $person->id, $shown(array_values($everyone)));
        $counts = [];
        foreach ($courses as $course) {
            $listed = $course->instructor_certification_id === null ? [] : $holders[$course->instructor_certification_id] ?? [];
            $counts[$course->id] = count(array_filter($listed, static fn (Person $person): bool => in_array($person->id, $kept, true)));
        }

        return $counts;
    }

    /**
     * Add a person to a course's instructors, granting them its certification by hand and making the
     * certification first where the course names none, and makes them active for the course, a renewal of
     * a holding that had ended among them. A person on the list already is left as they are, active or not.
     * The caller has its actor set.
     *
     * @param  ?Caller  $caller  Who is calling, who must be allowed to grant the certification, and to define one where it is yet to be made; null for a part that asks no caller, such as the samples.
     * @param  Course  $course  The course; it is given the certification it names after the addition.
     * @param  Person  $person  Who is added.
     * @return true|Refusal A refusal with code `permissionMissing` or `secondFactorNeeded` for a caller who
     *                      may not grant it or define it; `unknownReference` naming `courseId` for a
     *                      retired course; `notFound` where the certification it names is deleted; or
     *                      what the grant refuses:
     *                      `renewalMethodNotAllowed`, or for an instructor
     *                      certification that carries permissions `ownRecord` or `permissionNotHeld`,
     *                      so only a person who holds them by a role adds an instructor (CERT-11).
     */
    public function add(?Caller $caller, Course $course, Person $person): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($caller, $course, $person): true|Refusal {
            $locked = Course::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            if ($locked->retired_at !== null) {
                return new Refusal(RefusalCode::UnknownReference, 'That names nothing on record that is in use.', 'courseId names a retired course, which takes no new instructor.', ['courseId' => 'No course in use has that id.']);
            }
            $certification = $locked->instructor_certification_id === null ? null : $this->grants->findForUpdate($locked->instructor_certification_id);
            if ($locked->instructor_certification_id !== null && $certification === null) {
                return StandardRefusals::notFound();
            }
            if ($certification === null) {
                $may = $caller === null ? true : $this->grants->checkCreateAndGrant($caller);
                if ($may instanceof Refusal) {
                    return $may;
                }
                $certification = $this->grants->create(mb_substr(self::NAME_START.$locked->name, 0, self::NAME_MAX));
                $locked->instructor_certification_id = $certification->id;
                $locked->save();
            }
            $course->instructor_certification_id = $certification->id;
            if ($this->grants->listHolders($certification->id, [$person->id]) !== []) {
                return true;
            }
            $granted = $this->grants->grant($caller, $person, $certification);
            if ($granted instanceof Refusal) {
                return $granted;
            }
            $this->active->make($locked->id, $person->id);

            return true;
        });
    }

    /**
     * Take a person off a course's instructors: their holding of its certification ends, as a revocation
     * with the reason {@see self::REMOVED_REASON}, and they are active for it no more. The caller has its
     * actor set.
     *
     * @param  Caller  $caller  Who is calling, who must be allowed to revoke the certification.
     * @param  Course  $course  The course.
     * @param  Person  $person  Who is taken off.
     * @return true|Refusal A refusal with code `notFound` for a person not on the list, or
     *                      `permissionMissing` or `secondFactorNeeded` for a caller who may not revoke it.
     */
    public function remove(Caller $caller, Course $course, Person $person): true|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($caller, $course, $person): true|Refusal {
            $certification = $course->instructor_certification_id === null ? null : ($this->grants->getByKeys([$course->instructor_certification_id])[$course->instructor_certification_id] ?? null);
            if ($certification === null) {
                return StandardRefusals::notFound();
            }
            $revoked = $this->grants->revoke($caller, $person, $certification, self::REMOVED_REASON);
            if ($revoked instanceof Refusal) {
                return $revoked;
            }
            if (! $revoked) {
                return StandardRefusals::notFound();
            }
            $this->active->end($course->id, $person->id);

            return true;
        });
    }

    /**
     * Mark a person on a course's list active or not active for it (CERT-11). The course's row is taken
     * for update first, as an addition takes it. Left out, or as it stands already, nothing changes. It
     * announces nothing and tells nobody. The caller has its actor set.
     *
     * @param  Course  $course  The course.
     * @param  Person  $person  Who is marked.
     * @param  ?bool  $active  Whether they are to be active; null leaves it as it stands.
     * @return bool|Refusal Whether they are active now, or a refusal with code `notFound` for a person not on the list.
     */
    public function change(Course $course, Person $person, ?bool $active): bool|Refusal
    {
        return $this->connections->connection()->transaction(function () use ($course, $person, $active): bool|Refusal {
            $locked = Course::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            if ($locked->instructor_certification_id === null || $this->grants->listHolders($locked->instructor_certification_id, [$person->id]) === []) {
                return StandardRefusals::notFound();
            }
            $now = $this->active->activeAmong($locked->id, [$person->id]) !== [];
            if ($active === null || $active === $now) {
                return $now;
            }
            if ($active) {
                $this->active->make($locked->id, $person->id);
            } else {
                $this->active->end($locked->id, $person->id);
            }

            return $active;
        });
    }

    /**
     * Whether a person is on a course's list of instructors: they hold the certification it names for its
     * instructors.
     *
     * @param  Course  $course  The course.
     * @param  Person  $person  The person.
     */
    public function lists(Course $course, Person $person): bool
    {
        return $course->instructor_certification_id !== null && $this->grants->listHolders($course->instructor_certification_id, [$person->id]) !== [];
    }

    /**
     * Which of some people on a course's list are active for it, read in one statement.
     *
     * @param  Course  $course  The course.
     * @param  list<Person>  $people  People on its list.
     * @return list<int> The row keys of those active.
     */
    public function activeOf(Course $course, array $people): array
    {
        return $this->active->activeAmong($course->id, array_map(static fn (Person $person): int => $person->id, $people));
    }
}
