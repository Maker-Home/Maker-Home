<?php

declare(strict_types=1);

namespace App\Services\Courses;

use App\Contracts\PermissionAnswer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\Permission;
use App\Enums\Events\EventAudience;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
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
 * permission function answers they are in.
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
