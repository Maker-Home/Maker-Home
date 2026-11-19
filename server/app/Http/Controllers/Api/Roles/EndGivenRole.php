<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Permissions\RoleGrantService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * End a person's role now (docs/design.md PRM-7, SEC-21): it takes effect on the person's next request.
 * Nobody ends their own, and the last system admin's holding is not ended. A person whose name the caller
 * may not see is not found, by the API layer, before anything is done (R129).
 */
final readonly class EndGivenRole
{
    /**
     * @param  RoleGrantService  $grants  The holdings.
     * @param  ActedByCaller  $actors  Who is ending it: the caller's person, or an integration key.
     */
    public function __construct(
        private RoleGrantService $grants,
        private ActedByCaller $actors,
    ) {}

    /**
     * End it.
     *
     * @param  Person  $personId  The person the path named.
     * @param  RoleGrant  $givenRoleId  Their holding the path named.
     * @param  Request  $request  The request, which names the caller.
     * @return ?Refusal A refusal with code `ownRoles` or `lastSystemAdmin`.
     */
    public function __invoke(Person $personId, RoleGrant $givenRoleId, Request $request): ?Refusal
    {
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $ended = $this->grants->end($givenRoleId, $by);

        return $ended instanceof Refusal ? $ended : null;
    }
}
