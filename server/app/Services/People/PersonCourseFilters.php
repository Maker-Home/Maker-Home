<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Authorizer;
use App\Contracts\Courses\CourseStudents;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Models\Courses\Course;
use App\Services\Courses\CourseCertifications;
use App\Services\Courses\Courses;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Courses\StudentSet;
use App\Support\People\PersonFilter;
use App\Support\Refusal;

/**
 * The courses a list of people keeps to (docs/design.md ADM-1, EVT-1, API-5): the one reading of
 * `registeredForCourseId`, `completedCourseId` and `notCompletedCourseId` for the list, a person's place
 * in it and the people's report. Each stands alone and may name a course of its own. The first keeps to
 * the people registered for a class of the course; the other two to those who have, or have not,
 * completed it, out of everyone the list holds, which a caller asks only where they may view the
 * holdings of every certification the course grants, a holding limited to the course counting. An
 * instructor's list stays kept to their students, whatever the filters say (PRM-15).
 */
final readonly class PersonCourseFilters
{
    /** The field of the course whose registrants the list keeps to. */
    public const string REGISTERED_FOR = 'registeredForCourseId';

    /** The field of the course whose completers the list keeps to. */
    public const string COMPLETED = 'completedCourseId';

    /** The field of the course whose completers the list leaves out. */
    public const string NOT_COMPLETED = 'notCompletedCourseId';

    /** A course key no row has, whose completers are nobody. */
    private const int NO_COURSE = 0;

    /** The three fields, in the order the list reads them. */
    public const array FIELDS = [self::REGISTERED_FOR, self::COMPLETED, self::NOT_COMPLETED];

    /**
     * @param  Courses  $courses  The courses named.
     * @param  CourseCertifications  $certifications  What each grants.
     * @param  CourseStudents  $students  Who registered for a class of each, and who completed it.
     * @param  Authorizer  $permissions  Whether the caller may view the holdings of what it grants.
     */
    public function __construct(
        private Courses $courses,
        private CourseCertifications $certifications,
        private CourseStudents $students,
        private Authorizer $permissions,
    ) {}

    /**
     * The courses named, retired or not, by the field that names each; null under a field that names none,
     * or a course not on record, which {@see self::namesNone()} tells apart. A filter by id is never refused
     * for the record it names: it only narrows the list (API-5).
     *
     * @param  array<string, ?string>  $ids  Each course's public id as sent, by its field of {@see self::FIELDS}; null where none was.
     * @return array<string, ?Course>
     */
    public function courses(array $ids): array
    {
        $named = [];
        foreach (self::FIELDS as $field) {
            $id = $ids[$field] ?? null;
            $named[$field] = $id === null ? null : $this->courses->record($id);
        }

        return $named;
    }

    /**
     * Whether a field names a course not on record, which keeps nobody, as an id of none keeps nothing in
     * any list.
     *
     * @param  array<string, ?string>  $ids  Each course's public id as sent, by its field.
     * @param  array<string, ?Course>  $courses  The courses named, as {@see self::courses()} answers them.
     */
    public function namesNone(array $ids, array $courses): bool
    {
        foreach (self::FIELDS as $field) {
            if (($ids[$field] ?? null) !== null && ($courses[$field] ?? null) === null) {
                return true;
            }
        }

        return false;
    }

    /**
     * A filter kept to the courses named, for a caller who may ask each. Who completed a course is asked
     * only by a caller who holds the permission to view holdings somewhere; a course of none, or one some
     * certification of which the caller's holdings do not reach, keeps nobody, so the two are told apart by
     * nothing (API-5).
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PersonFilter  $filter  The filter as asked.
     * @param  array<string, ?Course>  $courses  The courses named, as {@see self::courses()} answers them.
     * @param  ?StudentSet  $among  The caller's students, for a caller who reaches only them; null otherwise.
     * @param  bool  $none  Whether a field names a course not on record ({@see self::namesNone()}).
     * @return PersonFilter|Refusal A refusal with code `permissionMissing` naming certifications.certificationHolding.view,
     *                              or `secondFactorNeeded`, for a caller who may view no holding and asks who completed a course.
     */
    public function keptTo(Caller $caller, PersonFilter $filter, array $courses, ?StudentSet $among, bool $none = false): PersonFilter|Refusal
    {
        foreach ([$courses[self::COMPLETED] ?? null, $courses[self::NOT_COMPLETED] ?? null] as $course) {
            if ($course === null) {
                continue;
            }
            $somewhere = $this->permissions->checkOperation($caller, Permission::CertificationsCertificationHoldingView);
            if ($somewhere !== true) {
                return $somewhere->code === RefusalCode::SecondFactorNeeded ? $somewhere : StandardRefusals::permissionMissing(Permission::CertificationsCertificationHoldingView);
            }
            foreach ($this->certifications->grantedOf([$course->id])[$course->id] ?? [] as $certification) {
                if ($this->permissions->checkRecord($caller, Permission::CertificationsCertificationHoldingView, $certification) !== true) {
                    $none = true;
                }
            }
        }

        return $this->forCourses($filter, $courses, $among, $none);
    }

    /**
     * A filter kept to the courses named: the one place the filter for a course is built, for the list, a
     * person's place in it and the people's report. Whether the caller may ask it is the caller's to check
     * first.
     *
     * @param  PersonFilter  $filter  The filter as asked.
     * @param  array<string, ?Course>  $courses  The courses named, by the field that names each.
     * @param  ?StudentSet  $among  The set to keep to, as an instructor's students; null for none.
     * @param  bool  $none  Whether the filter keeps nobody: a course not on record, or one the caller may not ask.
     */
    public function forCourses(PersonFilter $filter, array $courses, ?StudentSet $among = null, bool $none = false): PersonFilter
    {
        $registeredFor = $courses[self::REGISTERED_FOR] ?? null;
        $completed = $courses[self::COMPLETED] ?? null;
        $notCompleted = $courses[self::NOT_COMPLETED] ?? null;

        return new PersonFilter(
            words: $filter->words,
            searchesProfile: $filter->searchesProfile,
            standing: $filter->standing,
            planId: $filter->planId,
            suspended: $filter->suspended,
            hasSignIn: $filter->hasSignIn,
            sort: $filter->sort,
            savedMethod: $filter->savedMethod,
            holdsCertificationsToEnter: $filter->holdsCertificationsToEnter,
            hasComingRegistration: $filter->hasComingRegistration,
            among: $among,
            firstTermWaits: $filter->firstTermWaits,
            registered: $registeredFor === null ? null : $this->students->queryRegistered($registeredFor->id),
            // Nobody completed a course of the key 0, which no row has, so the filter keeps nobody.
            completed: $none ? $this->students->queryCompleted(self::NO_COURSE) : ($completed === null ? null : $this->students->queryCompleted($completed->id)),
            notCompleted: $notCompleted === null ? null : $this->students->queryCompleted($notCompleted->id),
        );
    }
}
