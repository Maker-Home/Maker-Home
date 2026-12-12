<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Contracts\PathRecordResolver;
use App\Enums\Catalogue\Permission;

/**
 * Resolves `permissionKey` in a path (docs/design.md PRM-8): a key of the catalogue, as its enum case. A
 * key the catalogue does not hold is not found.
 */
final readonly class PermissionKeyPathResolver implements PathRecordResolver
{
    /**
     * The permission a key names.
     *
     * @param  string  $value  The path segment.
     * @param  array<string, object>  $resolvedBefore  Nothing comes before it in a path.
     */
    #[\Override]
    public function resolve(string $value, array $resolvedBefore): ?Permission
    {
        return Permission::tryFrom($value);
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
