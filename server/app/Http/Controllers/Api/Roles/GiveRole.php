<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\Roles\GiveRoleRequest;
use App\Http\Resources\Roles\GivenRole;
use App\Models\People\Person;
use App\Services\Permissions\ActingPerson;
use App\Services\Permissions\HoldingNames;
use App\Services\Permissions\RoleGrantService;
use App\Services\Permissions\RoleService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Give a person a role (docs/design.md PRM-4, PRM-6, PRM-7, D127, D141). Only a holder of the global
 * admin permission gives a role, and can give any role, as the permission function answers. It takes
 * effect at once and is announced (`role.granted`). Nobody gives themselves a role. The role's powers count only once its holder has set up a second
 * factor (SEC-2). A role the person
 * holds already, with the end asked for, is answered as the holding they have; with another end it is
 * refused, and its end is changed by changeGivenRole.
 */
final readonly class GiveRole
{
    /**
     * @param  RoleService  $roles  Finds the role.
     * @param  RoleGrantService  $grants  Gives it.
     * @param  ActingPerson  $acting  The person giving it.
     * @param  HoldingNames  $names  Whether the caller may be told of the person's holdings.
     */
    public function __construct(
        private RoleService $roles,
        private RoleGrantService $grants,
        private ActingPerson $acting,
        private HoldingNames $names,
    ) {}

    /**
     * Give it.
     *
     * @param  Person  $personId  The person the path named.
     * @param  GiveRoleRequest  $request  The role and its end.
     * @return GivenRole|Refusal A refusal with code `unknownReference` for a role not in use, `ownRoles`
     *                           when the person is the caller, or `roleAlreadyHeld` when the person holds
     *                           the role with another end, or `notFound` for a person whose name the
     *                           caller may not see (R129).
     */
    public function __invoke(Person $personId, GiveRoleRequest $request): GivenRole|Refusal
    {
        if (! $this->names->shown(Caller::of($request), $personId)) {
            return StandardRefusals::notFound();
        }
        $role = $this->roles->find($request->roleId());
        if ($role === null) {
            return new Refusal(RefusalCode::UnknownReference, 'There is no such role.', 'roleId names no role in use.', ['roleId' => 'There is no such role.']);
        }
        $grant = $this->grants->give($personId, $role, $request->endsAt(), $this->acting->of($request));
        if ($grant instanceof Refusal) {
            return $grant;
        }

        return GivenRole::of($this->grants->views([$grant])[0]);
    }
}
