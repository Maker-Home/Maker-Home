<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\Certifications\CertificationGrants;
use App\Models\Certifications\Certification;
use App\Models\Courses\Course;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * A course's list of instructors (docs/design.md CERT-11, EVT-11): the people who hold the certification
 * the course names for its teachers, current or due for renewal, worked out each time from their holdings
 * and kept in no list of its own (P6). Adding a person grants it by hand, and taking one off revokes it,
 * each through the certifications part's own grant and revocation ({@see CertificationGrants}), which asks
 * of the caller what granting and revoking ask.
 *
 * The certification is made with the first instructor added, named "Instructor: " and the course's name,
 * and is an ordinary certification from then on. The course's row is taken for update before it is read,
 * so two additions at once take turns and the certification is made once. A person taken off the list
 * stays on the classes they are named on. Who is on the list is answered to the events part by
 * {@see CourseInstructorCheck}.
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
     * @param  ConnectionInterface  $database  The transaction each change runs in.
     * @param  CertificationGrants  $grants  Defines, grants and revokes the certification, and says who holds it.
     */
    public function __construct(
        private ConnectionInterface $database,
        private CertificationGrants $grants,
    ) {}

    /**
     * One page of a course's instructors, by name.
     *
     * @param  Course  $course  The course.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<Person>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(Course $course, PageRequest $page): Page|Refusal
    {
        if ($course->instructor_certification_id === null) {
            return $page->cursor === null ? new Page([], null) : StandardRefusals::malformed(['cursor' => 'This is not a cursor this list gave out.']);
        }

        return $this->grants->holdersPage($course->instructor_certification_id, $page);
    }

    /**
     * Add a person to a course's instructors, granting them its certification by hand and making the
     * certification first where the course names none. A person on the list already is left as they are.
     * The caller has its actor set.
     *
     * @param  ?Caller  $caller  Who is calling, who must be allowed to grant the certification, and to define one where it is yet to be made; null for a part that asks no caller, such as the samples.
     * @param  Course  $course  The course; it is given the certification it names after the addition.
     * @param  Person  $person  Who is added.
     * @return true|Refusal A refusal with code `permissionMissing` or `secondFactorNeeded` for a caller who
     *                      may not grant it or define it; `notFound` where the certification it names is
     *                      deleted, as for a retired course; or what the grant refuses:
     *                      `notGrantedByHand` or `renewalMethodNotAllowed`.
     */
    public function add(?Caller $caller, Course $course, Person $person): true|Refusal
    {
        return $this->database->transaction(function () use ($caller, $course, $person): true|Refusal {
            $locked = Course::query()->whereKey($course->id)->lockForUpdate()->firstOrFail();
            $certification = $locked->instructor_certification_id === null ? null : $this->grants->inUseForUpdate($locked->instructor_certification_id);
            if ($locked->instructor_certification_id !== null && $certification === null) {
                return StandardRefusals::notFound();
            }
            if ($certification === null) {
                $may = $caller === null ? true : $this->grants->mayDefineAndGrant($caller);
                if ($may instanceof Refusal) {
                    return $may;
                }
                $certification = $this->grants->define(mb_substr(self::NAME_START.$locked->name, 0, self::NAME_MAX));
                $locked->instructor_certification_id = $certification->id;
                $locked->save();
            }
            $course->instructor_certification_id = $certification->id;
            if ($this->grants->holdersAmong($certification->id, [$person->id]) !== []) {
                return true;
            }

            return $this->grants->grant($caller, $person, $certification);
        });
    }

    /**
     * Take a person off a course's instructors: their holding of its certification ends, as a revocation
     * with the reason {@see self::REMOVED_REASON}. The caller has its actor set.
     *
     * @param  Caller  $caller  Who is calling, who must be allowed to revoke the certification.
     * @param  Course  $course  The course.
     * @param  Person  $person  Who is taken off.
     * @return true|Refusal A refusal with code `notFound` for a person not on the list, or
     *                      `permissionMissing` or `secondFactorNeeded` for a caller who may not revoke it.
     */
    public function remove(Caller $caller, Course $course, Person $person): true|Refusal
    {
        return $this->database->transaction(function () use ($caller, $course, $person): true|Refusal {
            $certification = $course->instructor_certification_id === null ? null : ($this->grants->byKeys([$course->instructor_certification_id])[$course->instructor_certification_id] ?? null);
            if ($certification === null) {
                return StandardRefusals::notFound();
            }
            $revoked = $this->grants->revoke($caller, $person, $certification, self::REMOVED_REASON);
            if ($revoked instanceof Refusal) {
                return $revoked;
            }

            return $revoked ? true : StandardRefusals::notFound();
        });
    }

    /**
     * The certification each of some courses names for its teachers, in one statement.
     *
     * @param  list<Course>  $courses  The courses.
     * @return array<int, Certification> By the course's row key; a course that names none is left out.
     */
    public function certificationsOf(array $courses): array
    {
        $keys = [];
        foreach ($courses as $course) {
            if ($course->instructor_certification_id !== null) {
                $keys[$course->id] = $course->instructor_certification_id;
            }
        }
        $found = $this->grants->byKeys(array_values($keys));
        $named = [];
        foreach ($keys as $courseKey => $certificationKey) {
            if (isset($found[$certificationKey])) {
                $named[$courseKey] = $found[$certificationKey];
            }
        }

        return $named;
    }
}
