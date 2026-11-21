<?php

declare(strict_types=1);

namespace App\Services\People;

use App\Contracts\Courses\CourseStudents;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Courses\RosterScope;
use App\Models\Courses\Course;
use App\Services\Courses\CourseCertifications;
use App\Services\Courses\Courses;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Courses\StudentSet;
use App\Support\People\PersonFilter;
use App\Support\Refusal;

/**
 * The course a list of people keeps to, and whether they completed it (docs/design.md EVT-1, API-5): the
 * one reading of `course` and `courseCompleted` for the list and a person's place in it. A course named
 * keeps an instructor to their students through it, and a caller who lists every person to the people its
 * instructors would see, as the courses part says. Who completed it is asked only by a caller who may view
 * the holdings of every certification it grants, a holding limited to the course counting.
 */
final readonly class PersonCourseFilters
{
    /**
     * @param  Courses  $courses  The course named.
     * @param  CourseCertifications  $certifications  What it grants.
     * @param  CourseStudents  $students  The people its instructors would see, and who completed it.
     * @param  PermissionAnswer  $permissions  Whether the caller may view the holdings of what it grants.
     * @param  PersonListSight  $sight  Whether the caller may see standing, for a course that tells it.
     */
    public function __construct(
        private Courses $courses,
        private CourseCertifications $certifications,
        private CourseStudents $students,
        private PermissionAnswer $permissions,
        private PersonListSight $sight,
    ) {}

    /**
     * Why a caller who lists every person may not name a course: its roster scope is `notCompleted`, so its
     * people are, beside its registrants, the members in good standing alone, which tells who is in good
     * standing; it asks what a filter on standing asks, as the list of people asks it. A course that keeps
     * to its registrants asks nothing more. An instructor reaching only their students is not asked it.
     *
     * @param  Caller  $caller  A caller who lists every person.
     * @param  ?Course  $course  The course named; null for none.
     * @return ?Refusal A refusal with code `permissionMissing` naming the permission that shows standing, or `secondFactorNeeded`; null where it may be named.
     */
    public function standingRefusal(Caller $caller, ?Course $course): ?Refusal
    {
        if ($course === null || $course->rosterScope() !== RosterScope::NotCompleted) {
            return null;
        }
        $may = $this->sight->mayRead($caller, [VisibilityClass::Account]);

        return $may === true ? null : $may;
    }

    /**
     * The course named, retired or not; null where none was.
     *
     * @param  ?string  $courseId  Its public id as sent; null where none was.
     * @return Course|Refusal|null A refusal with code `unknownReference` naming `course` for one not on record.
     */
    public function course(?string $courseId): Course|Refusal|null
    {
        if ($courseId === null) {
            return null;
        }

        return $this->courses->record($courseId) ?? new Refusal(RefusalCode::UnknownReference, 'That course is not on record.', 'course names no course on record.', ['course' => 'It is not a course on record.']);
    }

    /**
     * A filter kept to a set of people and to who completed the course: the set given, or for a course
     * named and no set the people its instructors would see.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  PersonFilter  $filter  The filter as asked.
     * @param  ?Course  $course  The course named; null for none.
     * @param  ?bool  $completed  Whether they completed it; null where it was not asked.
     * @param  ?StudentSet  $among  The caller's students, for a caller who reaches only them; null otherwise.
     * @return PersonFilter|Refusal A refusal with code `permissionMissing` naming certifications.holding.view,
     *                              or `secondFactorNeeded`, for a caller who may not ask who completed it.
     */
    public function keptTo(Caller $caller, PersonFilter $filter, ?Course $course, ?bool $completed, ?StudentSet $among): PersonFilter|Refusal
    {
        if ($course !== null && $completed !== null) {
            foreach ($this->certifications->grantedOf([$course->id])[$course->id] ?? [] as $certification) {
                $may = $this->permissions->forRecord($caller, Permission::CertificationsHoldingView, $certification);
                if ($may !== true) {
                    return $may->code === RefusalCode::SecondFactorNeeded ? $may : StandardRefusals::permissionMissing(Permission::CertificationsHoldingView);
                }
            }
        }

        return $this->forCourse($filter, $course, $completed, $among);
    }

    /**
     * A filter kept to the people of a course and to who completed it: the one place the filter for a
     * course is built, for the list, a person's place in it and the people's report. Whether the caller may
     * ask it is the caller's to check first.
     *
     * @param  PersonFilter  $filter  The filter as asked.
     * @param  ?Course  $course  The course named; null for none.
     * @param  ?bool  $completed  Whether they completed it; null where it was not asked, and not read without a course.
     * @param  ?StudentSet  $among  The set to keep to in place of the people its instructors would see, as an instructor's students; null for none.
     */
    public function forCourse(PersonFilter $filter, ?Course $course, ?bool $completed, ?StudentSet $among = null): PersonFilter
    {
        return new PersonFilter(
            words: $filter->words,
            searchesProfile: $filter->searchesProfile,
            standing: $filter->standing,
            planId: $filter->planId,
            suspended: $filter->suspended,
            hasSignIn: $filter->hasSignIn,
            hasChatAccount: $filter->hasChatAccount,
            sort: $filter->sort,
            savedMethod: $filter->savedMethod,
            holdsCertificationsToEnter: $filter->holdsCertificationsToEnter,
            hasComingRegistration: $filter->hasComingRegistration,
            among: $among ?? ($course === null ? null : $this->students->seenByInstructorsOf($course->id)),
            completers: $course === null || $completed === null ? null : $this->students->completed($course->id),
            courseCompleted: $completed,
        );
    }
}
