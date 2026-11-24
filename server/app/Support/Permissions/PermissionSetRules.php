<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Catalogue\Permission;

/**
 * The one writer's rules of a set of permissions, a role's or a certification's (docs/design.md PRM-1, PRM-3,
 * PRM-7, PRM-12): each permission sent is one a role may hold, so a mine key or a permission built in alone is
 * refused there, since only its relationships or good standing give it; and whether a change raises what the
 * source gives, by one more permission. A role's form requests, the roles' service and the setting of what a
 * certification carries all read them here.
 */
final class PermissionSetRules
{
    /**
     * The fields of the permissions sent that no role, certification or key may hold, each by its place in the list.
     *
     * @param  array<mixed>  $permissions  The permissions as they arrived: a list of keys, checked by the rules.
     * @param  string  $holder  What holds them, for the words: `a role` or `a certification`.
     * @return array<string, string> Each failing field with its words.
     */
    public static function builtInSent(array $permissions, string $holder): array
    {
        $failing = [];
        foreach (array_values($permissions) as $index => $key) {
            $permission = is_string($key) ? Permission::tryFrom($key) : null;
            if ($permission !== null && ! $permission->roleMayHold()) {
                $failing["permissions.{$index}"] = "This permission is built in, so {$holder} can't hold it.";
            }
        }

        return $failing;
    }

    /**
     * The permissions as checked input holds them, each once, in the catalogue's order.
     *
     * @param  array<mixed>  $permissions  The checked keys.
     * @return list<Permission>
     */
    public static function permissionsOf(array $permissions): array
    {
        $keys = array_map('strval', $permissions);

        return array_values(array_filter(Permission::cases(), static fn (Permission $permission): bool => in_array($permission->value, $keys, true)));
    }

    /**
     * Whether a change raises what a source gives: one more permission than it holds now.
     *
     * @param  list<Permission>  $held  The permissions it holds now.
     * @param  ?list<Permission>  $permissions  The permissions asked for, if any.
     */
    public static function raises(array $held, ?array $permissions): bool
    {
        return $permissions !== null && array_diff(
            array_map(static fn (Permission $permission): string => $permission->value, $permissions),
            array_map(static fn (Permission $permission): string => $permission->value, $held),
        ) !== [];
    }
}
