<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\PathRecordResolver;
use App\Models\Permissions\Role;

/**
 * Resolves `roleId` in a path (docs/design.md SEC-10): a role in use, by its public id. A retired role,
 * like one that never was, is not found.
 */
final readonly class RolePathResolver implements PathRecordResolver
{
    /**
     * @param  RoleService  $roles  The roles.
     */
    public function __construct(private RoleService $roles) {}

    /**
     * The role an id names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Role
    {
        return $this->roles->find($value);
    }

    /**
     * None: its id is judged as a first record.
     */
    #[\Override]
    public function parentParameter(): ?string
    {
        return null;
    }
}
