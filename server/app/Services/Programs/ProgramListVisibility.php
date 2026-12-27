<?php

declare(strict_types=1);

namespace App\Services\Programs;

use App\Contracts\Authorizer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\Permission;
use App\Enums\Sessions\ProgramAudience;
use App\Models\Programs\Program;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Programs\ProgramForAudience;
use App\Support\Programs\ProgramsFor;
use App\Support\Refusal;

/**
 * Which filters a caller may use on the list of programs, and which programs it shows them
 * (ADM-1, EVT-17, EVT-18, REP-10, CERT-11, SEC-10, SEC-28): the one answer for the list
 * itself and for a program's place in it.
 *
 * The filters on demand are taken only from a caller who reads the demand for every program, and a person
 * other than the caller's own as the instructor only from one who sees the instructors of every program;
 * any other caller is refused as a missing permission is, and the refusal is counted as a security event
 * once the operation's transaction has ended, so its rollback does not take the count. A caller who holds
 * the permission for every program is shown them all, and so is a caller nobody signed in, a visitor, who is
 * shown every program not retired for the public Classes page (POR-8); anyone else the programs of the
 * audiences the permission function answers they are in. Anyone reads any program not retired by its id.
 */
final readonly class ProgramListVisibility
{
    /**
     * @param  Authorizer  $permissions  Which programs the caller reaches, and whether they read the demand and the instructors of every one.
     * @param  RefusedPermissions  $refusals  Counts a refused filter as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     */
    public function __construct(
        private Authorizer $permissions,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
    ) {}

    /**
     * The refusal of a filter the caller may not use, before anything is read; null where they may use every one sent.
     *
     * @param  Caller  $caller  The caller.
     * @param  bool  $byDemand  Whether a filter on demand is sent: needing a teacher, or unmet demand.
     * @param  ?string  $instructorId  The public id of the person sent as the instructor; null where none is.
     * @param  bool  $byInstructorCertification  Whether the filter on the certification a program's instructors hold is sent.
     * @return ?Refusal A refusal with code `permissionMissing` for a filter on demand from a caller who does
     *                  not read the demand for every program, for a person other than the caller's own
     *                  from one who does not see the instructors of every program, or for the certification
     *                  its instructors hold from one who neither reads nor manages every program, as a program gives it
     *                  (CERT-11); or `secondFactorNeeded` where only their roles would let them and those
     *                  powers are not live.
     */
    public function refusedFilter(Caller $caller, bool $byDemand, ?string $instructorId, bool $byInstructorCertification = false): ?Refusal
    {
        if ($byInstructorCertification) {
            $every = $this->permissions->checkAllRecords($caller, Permission::EventsProgramView);
            if ($every !== true && $this->permissions->checkAllRecords($caller, Permission::EventsProgramEdit) !== true) {
                return $this->counted($caller, $every);
            }
        }
        if ($byDemand) {
            $demand = $this->permissions->checkAllRecords($caller, Permission::EventsDemandView);
            if ($demand !== true) {
                return $this->counted($caller, $demand);
            }
        }
        if ($instructorId !== null && $instructorId !== $caller->personId?->value) {
            $instructors = $this->permissions->checkAllRecords($caller, Permission::EventsProgramInstructorView);
            if ($instructors !== true) {
                return $this->counted($caller, $instructors);
            }
        }

        return null;
    }

    /**
     * The audiences whose programs the caller reaches: null for every one, to a caller who holds the
     * permission for every program; otherwise those the permission function answers the caller is in.
     *
     * @param  Caller  $caller  The caller.
     * @return ?list<ProgramAudience>
     */
    public function audiencesOf(Caller $caller): ?array
    {
        if ($this->permissions->checkAllRecords($caller, Permission::EventsProgramView) === true) {
            return null;
        }

        return array_values(array_filter(ProgramAudience::cases(), fn (ProgramAudience $audience): bool => $this->permissions->checkRecord($caller, [Permission::EventsProgramView, Permission::EventsProgramMineView], new ProgramsFor($audience)) === true));
    }

    /**
     * The audiences whose programs the list of programs shows the caller (EVT-17, POR-8): null
     * for every one, to a caller who holds the permission for every program; every audience to a caller
     * nobody signed in, a visitor, for the public Classes page; to anyone else, what {@see audiencesOf()}
     * answers.
     *
     * @param  Caller  $caller  The caller.
     * @return ?list<ProgramAudience>
     */
    public function listedAudiences(Caller $caller): ?array
    {
        $reached = $this->audiencesOf($caller);

        return $reached === null || $caller->signedInPersonId() !== null ? $reached : ProgramAudience::cases();
    }

    /**
     * Whether a caller reads one program by its id (EVT-17, POR-8): anyone, a visitor too, reads
     * a program not retired, whatever its audience, since nothing on it is secret; a retired program is read by a
     * caller who holds the permission to read or to manage every program alone, and answered to anyone else
     * as an id that names none.
     *
     * @param  Caller  $caller  The caller.
     * @param  Program|ProgramForAudience  $named  The program the path names: a retired one as its plain record.
     * @return true|Refusal A refusal with code `notFound` for a retired program, to a caller who does not read
     *                      every program.
     */
    public function readsProgram(Caller $caller, Program|ProgramForAudience $named): true|Refusal
    {
        if ($named instanceof ProgramForAudience) {
            return true;
        }
        if ($this->permissions->checkAllRecords($caller, Permission::EventsProgramView) === true || $this->permissions->checkAllRecords($caller, Permission::EventsProgramEdit) === true) {
            return true;
        }

        return StandardRefusals::notFound();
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
            $this->refusals->countPermissionRefusal($caller->logName());
        });

        return $refusal;
    }
}
