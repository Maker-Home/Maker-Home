<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Models\Permissions\Role;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\Permissions\RoleService;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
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
     * @param  ActedByCaller  $actors  Who is retiring it: the caller's person, or an integration key.
     */
    public function __construct(
        private RoleService $roles,
        private ActedByCaller $actors,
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
        $by = $this->actors->of(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $retired = $this->roles->retire($roleId, $by);

        return $retired instanceof Refusal ? $retired : null;
    }
}
