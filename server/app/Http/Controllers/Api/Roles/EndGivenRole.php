<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Models\People\Person;
use App\Models\Permissions\RoleGrant;
use App\Services\Permissions\ActingPerson;
use App\Services\Permissions\RoleGrantService;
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
     * @param  ActingPerson  $acting  The person ending it.
     */
    public function __construct(
        private RoleGrantService $grants,
        private ActingPerson $acting,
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
        $ended = $this->grants->end($givenRoleId, $this->acting->of($request));

        return $ended instanceof Refusal ? $ended : null;
    }
}
