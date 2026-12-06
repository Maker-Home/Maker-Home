<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventAudience;
use App\Models\Courses\Course;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Courses\CourseForAudience;
use App\Support\Courses\CoursesFor;
use App\Support\Refusal;

/**
 * Which filters a caller may use on the list of courses, and which courses it shows them
 * (docs/design.md ADM-1, EVT-17, EVT-18, REP-10, CERT-11, SEC-10, SEC-28): the one answer for the list
 * itself and for a course's place in it.
 *
 * The filters on demand are taken only from a caller who reads the demand for every course, and a person
 * other than the caller's own as the instructor only from one who sees the instructors of every course;
 * any other caller is refused as a missing permission is, and the refusal is counted as a security event
 * once the operation's transaction has ended, so its rollback does not take the count. A caller who holds
 * the permission for every course is shown them all; anyone else the courses of the audiences the
 * permission function answers they are in. A caller nobody signed in, a visitor, is shown the courses for
 * everyone whole and those for members short ({@see visitorsAudiences()}).
 */
final readonly class CourseListSight
{
    /**
     * @param  PermissionAnswer  $permissions  Which courses the caller reaches, and whether they read the demand and the instructors of every one.
     * @param  RefusedPermissions  $refusals  Counts a refused filter as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
    ) {}

    /**
     * The refusal of a filter the caller may not use, before anything is read; null where they may use every one sent.
     *
     * @param  Caller  $caller  The caller.
     * @param  bool  $byDemand  Whether a filter on demand is sent: needing a teacher, or meeting demand.
     * @param  ?string  $instructorId  The public id of the person sent as the instructor; null where none is.
     * @return ?Refusal A refusal with code `permissionMissing` for a filter on demand from a caller who does
     *                  not read the demand for every course, or for a person other than the caller's own
     *                  from one who does not see the instructors of every course; or `secondFactorNeeded`
     *                  where only their roles would let them and those powers are not live.
     */
    public function refusedFilter(Caller $caller, bool $byDemand, ?string $instructorId): ?Refusal
    {
        if ($byDemand) {
            $demand = $this->permissions->holdsForEveryRecord($caller, Permission::EventsDemandView);
            if ($demand !== true) {
                return $this->counted($caller, $demand);
            }
        }
        if ($instructorId !== null && $instructorId !== $caller->personId?->value) {
            $instructors = $this->permissions->holdsForEveryRecord($caller, Permission::EventsCourseInstructorView);
            if ($instructors !== true) {
                return $this->counted($caller, $instructors);
            }
        }

        return null;
    }

    /**
     * The audiences whose courses the caller reaches: null for every one, to a caller who holds the
     * permission for every course; otherwise those the permission function answers the caller is in.
     *
     * @param  Caller  $caller  The caller.
     * @return ?list<EventAudience>
     */
    public function audiencesOf(Caller $caller): ?array
    {
        if ($this->permissions->holdsForEveryRecord($caller, Permission::EventsCourseView) === true) {
            return null;
        }

        return array_values(array_filter(EventAudience::cases(), fn (EventAudience $audience): bool => $this->permissions->forRecord($caller, [Permission::EventsCourseView, Permission::EventsCourseMineView], new CoursesFor($audience)) === true));
    }

    /**
     * The audiences whose courses a caller nobody signed in is listed, each whole or short (docs/design.md
     * POR-8, EVT-2): to such a caller who does not hold the permission for every course, the courses for
     * everyone whole, and those of every other audience short, as the calendar lists an event for members;
     * to any other caller, the audiences the permission function answers, each whole, and none short.
     *
     * @param  Caller  $caller  The caller.
     * @param  ?list<EventAudience>  $reached  What {@see audiencesOf()} answered the caller.
     * @return array{whole: ?list<EventAudience>, short: list<EventAudience>} The audiences listed whole, null for every one, and those listed short.
     */
    public function visitorsAudiences(Caller $caller, ?array $reached): array
    {
        if ($reached === null || $caller->signedInPersonId() !== null) {
            return ['whole' => $reached, 'short' => []];
        }
        $whole = in_array(EventAudience::Everyone, $reached, true) ? $reached : [...$reached, EventAudience::Everyone];

        return ['whole' => $whole, 'short' => array_values(array_filter(EventAudience::cases(), static fn (EventAudience $audience): bool => ! in_array($audience, $whole, true)))];
    }

    /**
     * Whether a caller reads one course by its id (docs/design.md EVT-17, POR-8): a caller who holds the
     * permission to read or to manage every course reads any; anyone else, a visitor too, reads a course not
     * retired that is for everyone, and one for members where the permission function says they can come to
     * it. A retired course is answered to anyone else as an id that names none.
     *
     * @param  Caller  $caller  The caller.
     * @param  Course|CourseForAudience  $named  The course the path names: a retired one as its plain record.
     * @return true|Refusal A refusal with code `notFound` for a retired course; for a course for members, the
     *                      permission function's: `audienceExcludes` to a person outside its audience, or
     *                      `permissionMissing` to a caller nobody signed in.
     */
    public function readsCourse(Caller $caller, Course|CourseForAudience $named): true|Refusal
    {
        if ($this->permissions->holdsForEveryRecord($caller, Permission::EventsCourseView) === true || $this->permissions->holdsForEveryRecord($caller, Permission::EventsCourseEdit) === true) {
            return true;
        }
        if (! $named instanceof CourseForAudience) {
            return StandardRefusals::notFound();
        }

        return $named->course->audience === EventAudience::Everyone ? true : $this->permissions->forRecord($caller, [Permission::EventsCourseView, Permission::EventsCourseMineView], $named);
    }

    /**
     * A refusal, counted as a security event once the operation's transaction has ended.
     *
     * @param  Caller  $caller  The caller refused.
     * @param  Refusal  $refusal  The refusal.
     */
    private function counted(Caller $caller, Refusal $refusal): Refusal
    {
        $this->after->run(function () use ($caller): void {
            $this->refusals->refusedPermission($caller->logName());
        });

        return $refusal;
    }
}
