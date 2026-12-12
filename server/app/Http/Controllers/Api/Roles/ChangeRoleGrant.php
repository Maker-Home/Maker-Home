<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Http\Requests\Roles\ChangeRoleGrantRequest;
use App\Http\Resources\Roles\RoleGrant as RoleGrantResource;
use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Permissions\PersonMentions;
use App\Services\Permissions\RoleGrantService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Change when a person's role ends (docs/design.md PRM-5, PRM-6, PRM-7): a new end, or none, and, where it
 * is sent, the one record the holding is limited to, or none. Nobody changes their own, and the last
 * system admin's holding is not given an end. A person the caller may
 * not read is refused, by the API layer, before anything is done (R129).
 */
final readonly class ChangeRoleGrant
{
    /**
     * @param  RoleGrantService  $grants  The holdings.
     * @param  ActedByCaller  $actors  Who is changing it: the caller's person, or an integration key.
     * @param  PersonMentions  $mentions  Whose mentions the caller is given.
     */
    public function __construct(
        private RoleGrantService $grants,
        private ActedByCaller $actors,
        private PersonMentions $mentions,
    ) {}

    /**
     * Change it.
     *
     * @param  Person  $personId  The person the path named.
     * @param  RoleGrant  $roleGrantId  Their holding the path named.
     * @param  ChangeRoleGrantRequest  $request  The new end.
     * @return RoleGrantResource|Refusal A refusal with code `ownRoles`, `lastSystemAdmin`, `limitNotAllowed` for a
     *                                   limit the role gives nothing under, `unknownReference` for a limit's record
     *                                   that is not there, or `roleAlreadyHeld` when another holding of the role
     *                                   carries that limit.
     */
    public function __invoke(Person $personId, RoleGrant $roleGrantId, ChangeRoleGrantRequest $request): RoleGrantResource|Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $changed = $this->grants->change($roleGrantId, $request->endsAt(), $by, $request->sentLimit(), $request->limit());
        if ($changed instanceof Refusal) {
            return $changed;
        }

        return RoleGrantResource::of($this->grants->views([$changed])[0], $this->mentions->givenTo(Caller::of($request)));
    }
}
