<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\PermissionListFields;
use App\Models\Permissions\Role;
use App\Support\Api\InputIdNames;
use App\Support\Permissions\PermissionSetRules;
use Illuminate\Validation\Validator;

/**
 * What a role's form request reads (PRM-1, PRM-3, PRM-7): the name, the permissions it holds,
 * the whole list, each a key of the catalogue that a role may hold, and the certifications it needs. A
 * permission sent twice is held once. The rules are those of every set of permissions
 * ({@see PermissionSetRules}).
 */
trait ReadsRole
{
    /** The most permissions one list may name: more than the catalogue holds. */
    private const int MOST_PERMISSIONS = 600;

    /**
     * The rules of the permissions, a list of keys of the catalogue.
     *
     * @param  string  $presence  How the list must be there: `present` or `sometimes`.
     * @return array<string, list<mixed>>
     */
    private static function permissionRules(string $presence): array
    {
        return [
            'permissions' => [$presence, 'list', 'max:'.self::MOST_PERMISSIONS],
            'permissions.*' => PermissionListFields::itemRules(),
        ];
    }

    /**
     * The check that each permission is one a role may hold.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['permissions' => function (Validator $validator): void {
            $permissions = $this->input('permissions');
            if (! $validator->errors()->isEmpty() || ! is_array($permissions)) {
                return;
            }
            foreach (PermissionSetRules::builtInSent($permissions, 'a role') as $field => $words) {
                $validator->errors()->add($field, $words);
            }
        }];
    }

    /**
     * The rules of the certifications a role needs, a list of ids each once.
     *
     * @param  string  $presence  How the list must be there: `sometimes`.
     * @return array<string, list<string>>
     */
    private static function needsRules(string $presence): array
    {
        return [
            'needsCertifications' => [$presence, 'list', 'max:'.Role::MOST_NEEDED_CERTIFICATIONS],
            'needsCertifications.*' => ['string', 'distinct', 'regex:'.InputIdNames::ID_PATTERN],
        ];
    }

    /**
     * The ids of the certifications sent as needed, in the order sent; null when none were sent.
     *
     * @return ?list<string>
     */
    public function needsCertifications(): ?array
    {
        $needs = $this->validated('needsCertifications');
        if (! is_array($needs)) {
            return null;
        }

        return array_values(array_filter($needs, is_string(...)));
    }

    /**
     * The name sent; null when it was not.
     */
    public function name(): ?string
    {
        $name = $this->validated('name');

        return is_string($name) ? $name : null;
    }

    /**
     * The permissions sent, each once, in the catalogue's order; null when they were not.
     *
     * @return ?list<Permission>
     */
    public function permissions(): ?array
    {
        $permissions = $this->validated('permissions');
        if (! is_array($permissions)) {
            return null;
        }

        return PermissionSetRules::permissionsOf($permissions);
    }
}
