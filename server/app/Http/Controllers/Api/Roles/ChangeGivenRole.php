<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Http\Requests\Roles\ChangeGivenRoleRequest;
use App\Http\Resources\Roles\GivenRole;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\ActingPerson;
use App\Services\Permissions\HoldingNames;
use App\Services\Permissions\RoleGrantService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Change when a person's role ends (docs/design.md PRM-6, PRM-7): a new end, or none. Nobody changes
 * their own, and the last system admin's holding is not given an end.
 */
final readonly class ChangeGivenRole
{
    /**
     * @param  RoleGrantService  $grants  The holdings.
     * @param  ActingPerson  $acting  The person changing it.
     * @param  HoldingNames  $names  Whether the caller may be told of the person's holdings.
     */
    public function __construct(
        private RoleGrantService $grants,
        private ActingPerson $acting,
        private HoldingNames $names,
    ) {}

    /**
     * Change it.
     *
     * @param  Person  $personId  The person the path named.
     * @param  RoleGrant  $givenRoleId  Their holding the path named.
     * @param  ChangeGivenRoleRequest  $request  The new end.
     * @return GivenRole|Refusal A refusal with code `ownRoles` or `lastSystemAdmin`, or `notFound` for a
     *                           person whose name the caller may not see.
     */
    public function __invoke(Person $personId, RoleGrant $givenRoleId, ChangeGivenRoleRequest $request): GivenRole|Refusal
    {
        if (! $this->names->shown(Caller::of($request), $personId)) {
            return StandardRefusals::notFound();
        }
        $changed = $this->grants->changeEnd($givenRoleId, $request->endsAt(), $this->acting->of($request));
        if ($changed instanceof Refusal) {
            return $changed;
        }

        return GivenRole::of($this->grants->views([$changed])[0]);
    }
}
