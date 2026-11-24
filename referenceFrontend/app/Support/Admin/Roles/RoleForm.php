<?php

declare(strict_types=1);

namespace App\Support\Admin\Roles;

use App\ApiClient\PermissionKey;
use App\ApiClient\Role;
use App\Support\Admin\FormInput;
use Illuminate\Http\Request;
use Illuminate\Support\HtmlString;

/**
 * The permissions a form that sets them sends, as the API takes them (docs/design.md PRM-3): a list of
 * single permissions, each its key, ticked in the permissions component. A role's form, a certification's
 * form and a new key's form send them under one field, a list, and nothing is sent for a cell or a tick:
 * the component sends the single permissions under it.
 */
final class RoleForm
{
    /** The form's field that holds the single permissions ticked, as a list. */
    public const string PERMISSIONS = 'permissions';

    /**
     * Whether a list of permissions carries All permissions: the global admin permission, which the server
     * answers as every permission, any added later included (docs/design.md D295).
     *
     * @param  list<string>  $permissions  The keys.
     */
    public static function hasAllPermissions(array $permissions): bool
    {
        return in_array(PermissionKey::SystemGlobalAdmin->value, $permissions, true);
    }

    /**
     * The permissions the form sent, each once, in the order sent.
     *
     * @param  Request  $request  The form.
     * @return list<string>
     */
    public static function permissions(Request $request): array
    {
        return array_values(array_unique(FormInput::values($request, self::PERMISSIONS)));
    }

    /**
     * What a role's form draws at the right of each opened permission: a chip for each other role that
     * holds it, by the permission's key. A role with All permissions holds every one.
     *
     * @param  list<Role>  $roles  The roles, as `listRoles` answers them.
     * @param  ?string  $except  The role the form is of, which is left out; null for a new role.
     * @param  list<string>  $keys  Every key the form draws.
     * @return array<string, HtmlString>
     */
    public static function chips(array $roles, ?string $except, array $keys): array
    {
        $holders = [];
        foreach ($roles as $role) {
            if ($role->id === $except) {
                continue;
            }
            $held = self::hasAllPermissions($role->permissions) ? $keys : $role->permissions;
            foreach ($held as $key) {
                $holders[$key][] = '<span class="badge bg-secondary-lt" data-testid="roleChip">'.e($role->name).'</span>';
            }
        }

        return array_map(static fn (array $chips): HtmlString => new HtmlString(implode(' ', $chips)), $holders);
    }
}
