<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Models\Permissions\Role;
use App\Services\Permissions\ActingPerson;
use App\Services\Permissions\RoleService;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Retire a role (docs/design.md PRM-3, PRM-7, R211): it gives nothing from then on. A role still given to
 * someone is not retired; each holding is ended first. The starting role the system sends notices to, the
 * board's, is never retired.
 */
final readonly class RetireRole
{
    /**
     * @param  RoleService  $roles  The roles.
     * @param  ActingPerson  $acting  The person retiring it.
     */
    public function __construct(
        private RoleService $roles,
        private ActingPerson $acting,
    ) {}

    /**
     * Retire it.
     *
     * @param  Role  $roleId  The role the path named.
     * @param  Request  $request  The request, which names the caller.
     * @return ?Refusal A refusal with code `roleStillHeld` while someone holds it, or `noticesGoToRole` for the
     *                  starting role the system sends notices to.
     */
    public function __invoke(Role $roleId, Request $request): ?Refusal
    {
        $retired = $this->roles->retire($roleId, $this->acting->of($request));

        return $retired instanceof Refusal ? $retired : null;
    }
}
