<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Roles;

use App\Models\Permissions\Role;
use App\Services\Permissions\RoleService;
use App\Support\Refusal;

/**
 * Retire a role (docs/design.md PRM-3, PRM-7): it gives nothing from then on. A role still given to
 * someone is not retired; each holding is ended first.
 */
final readonly class RetireRole
{
    /**
     * @param  RoleService  $roles  The roles.
     */
    public function __construct(private RoleService $roles) {}

    /**
     * Retire it.
     *
     * @param  Role  $roleId  The role the path named.
     * @return ?Refusal A refusal with code `roleStillHeld` while someone holds it.
     */
    public function __invoke(Role $roleId): ?Refusal
    {
        $retired = $this->roles->retire($roleId);

        return $retired instanceof Refusal ? $retired : null;
    }
}
