<?php

declare(strict_types=1);

namespace App\Services\Sessions\Practice;

use App\Contracts\People\PersonRepository;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\Sessions\ProgramInstructorList;
use App\Contracts\Sessions\Teaching;
use App\Enums\CallerType;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\Relationship;
use App\Services\Permissions\PermissionFunction;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Who is given the practice session (docs/design.md EVT-48): a person signed in, by a token not issued for one
 * record, to whom teaching is offered, one who teaches a class that counts now or may schedule one, as the read
 * of who is calling says. Each is its instructor, so a permission reaches it where the relationship `instructor`
 * gives it, as on a class they teach. Nobody else reaches it, a key included, and a caller who does not is
 * answered exactly as for an id that names nothing. As on a real class, the relationship holds only while the
 * person's second factor is live in the session.
 */
final readonly class PracticeAuthorization
{
    /**
     * @param  PersonRepository  $people  The person signed in.
     * @param  Teaching  $teaching  Whether the person teaches a class that counts now.
     * @param  ProgramInstructorList  $programInstructors  Whether the person may schedule a class.
     * @param  RolePowers  $powers  Whether the person's second factor is live in the session.
     */
    public function __construct(
        private PersonRepository $people,
        private Teaching $teaching,
        private ProgramInstructorList $programInstructors,
        private RolePowers $powers,
    ) {}

    /**
     * Whether the caller is given the practice session.
     *
     * @param  Caller  $caller  Who is calling.
     */
    public function isAuthorized(Caller $caller): bool
    {
        $personId = $caller->signedInPersonId();
        if ($personId === null || $caller->type() !== CallerType::Person) {
            return false;
        }
        $person = $this->people->find($personId->value);

        return $person !== null && ($this->teaching->isInstructor($person) || $this->programInstructors->hasSchedulableProgram($person->id));
    }

    /**
     * The refusal of an operation that a permission of the practice session's instructor gives, to a person who
     * reaches it while their second factor is not live, in the words a real class gives; null where it is live,
     * and for an operation that asks no permission, which is answered as it is to anyone.
     *
     * @param  Caller  $caller  A caller who reaches the practice session.
     * @param  ?Permission  $permission  The permission the operation asks; null for a public one.
     */
    public function lapsed(Caller $caller, ?Permission $permission): ?Refusal
    {
        if ($permission === null || $this->powers->isLive($caller)) {
            return null;
        }

        return PermissionFunction::secondFactorNeededToTeach($permission->mine() ?? $permission);
    }

    /**
     * Whether a permission reaches the practice session's records for its instructor: its own twin for one's own
     * records is given by the relationship `instructor`, or `programInstructor` for its program, as on a class
     * they teach.
     *
     * @param  Permission  $permission  The permission.
     */
    public static function isGrantedByRelationship(Permission $permission): bool
    {
        $twin = $permission->isMine() ? $permission : ($permission->mine() ?? $permission);
        $through = $twin->builtInRelationships();

        return in_array(Relationship::Instructor, $through, true) || in_array(Relationship::ProgramInstructor, $through, true);
    }
}
