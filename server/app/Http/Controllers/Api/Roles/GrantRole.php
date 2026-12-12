<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Http\Middleware\ResolveInputIds;
use App\Http\Requests\Roles\GrantRoleRequest;
use App\Http\Resources\Roles\RoleGrant;
use App\Models\People\Person;
use App\Models\Permissions\Role;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Permissions\PersonMentions;
use App\Services\Permissions\RoleGrantService;
use App\Support\Api\Caller;
use App\Support\Api\InputRecords;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Give a person a role (docs/design.md PRM-4, PRM-6, PRM-7, D127, D141). Only a holder of the global
 * admin permission gives a role, and can give any role, as the permission function answers. It takes
 * effect at once and is announced (`role.granted`), and giving a role that makes the person a system
 * admin is told to the board afterwards. Nobody gives themselves a role. The role's powers count only once its holder has set up a second
 * factor (SEC-2). A role the person
 * holds already, under the same limit and with the end asked for, is answered as the holding they have;
 * with another end it is refused, and its end is changed by changeRoleGrant. A holding may be limited to
 * one record (PRM-5): the role's permissions that may be limited to the record's type are then given on
 * that record alone, and its others are not given at all. A role that gives nothing that may be limited to
 * the type is refused a limit of it. One person may hold one role under several limits. A person the caller may not read is not
 * found, by the API layer, before the input or the reauthentication is looked at (R129).
 *
 * An integration key given the global admin permission gives a role as a person does, and the holding
 * records the key as who gave it (API-22). A key never gives its maker a role. Until the migration that
 * keeps the key has run, a key is refused as unavailable.
 */
final readonly class GrantRole
{
    /**
     * @param  RoleGrantService  $grants  Gives it.
     * @param  ActedByCaller  $actors  Who is giving it: the caller's person, or an integration key.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     * @param  KeyColumns  $keyColumns  Whether a holding keeps the key yet.
     */
    public function __construct(
        private RoleGrantService $grants,
        private ActedByCaller $actors,
        private PersonMentions $mentions,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Give it.
     *
     * @param  Person  $personId  The person the path named.
     * @param  GrantRoleRequest  $request  The role and its end.
     * @return RoleGrant|Refusal A refusal with code `unknownReference` for a role not in use or a limit's
     *                           record that is not there, `ownRoles` when the person is the caller, or the maker of the key that calls, `unavailable` for a key
     *                           while the update that keeps it has not run,
     *                           `limitNotAllowed` for a limit the role gives nothing under, or
     *                           `roleAlreadyHeld` when the person holds the role under the same limit with
     *                           another end.
     */
    public function __invoke(Person $personId, GrantRoleRequest $request): RoleGrant|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'give roles', ['role_grants.granted_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $role = InputRecords::of($request)->one('roleId', Role::class);
        if ($role === null) {
            return ResolveInputIds::unknown('roleId');
        }
        $grant = $this->grants->grantRole($personId, $role, $request->endsAt(), $by, $request->limit());
        if ($grant instanceof Refusal) {
            return $grant;
        }

        return RoleGrant::of($this->grants->views([$grant])[0], $this->mentions->givenTo(Caller::of($request)));
    }
}
