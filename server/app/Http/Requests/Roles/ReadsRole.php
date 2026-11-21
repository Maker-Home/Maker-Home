<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Enums\Catalogue\Permission;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\PermissionSetRules;
use Illuminate\Validation\Validator;

/**
 * What a role's form request reads (docs/design.md PRM-2, PRM-3, PRM-7): the name, a level in each of the
 * eight areas, the permissions apart, each a key of the catalogue that stands apart from the levels, and
 * the certifications it needs. A
 * permission sent twice is carried once. The rules are those of every set of permissions
 * ({@see PermissionSetRules}).
 */
trait ReadsRole
{
    /**
     * The rules of the levels, each area's level required whenever the levels are sent.
     *
     * @param  string  $presence  How the areas must be there: `required`, or `required_with:levels`.
     * @return array<string, list<mixed>>
     */
    private static function levelRules(string $presence): array
    {
        return PermissionSetRules::levelRules($presence);
    }

    /**
     * The check that each permission apart stands apart.
     *
     * @return array<string, \Closure(Validator): void> Each check by the field it can fail.
     */
    public function after(): array
    {
        return ['permissionsApart' => function (Validator $validator): void {
            $apart = $this->input('permissionsApart');
            if (! $validator->errors()->isEmpty() || ! is_array($apart)) {
                return;
            }
            foreach (PermissionSetRules::apartAtALevel($apart, 'a role') as $field => $words) {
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
            'needsCertifications' => [$presence, 'list', 'max:50'],
            'needsCertifications.*' => ['string', 'distinct', 'regex:/^[A-Za-z0-9]{22,64}$/'],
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
     * The levels sent; null when they were not.
     */
    public function levels(): ?AreaLevels
    {
        $levels = $this->validated('levels');
        if (! is_array($levels)) {
            return null;
        }

        return PermissionSetRules::levelsOf($levels);
    }

    /**
     * The permissions apart sent, each once, in the catalogue's order; null when they were not.
     *
     * @return ?list<Permission>
     */
    public function permissionsApart(): ?array
    {
        $apart = $this->validated('permissionsApart');
        if (! is_array($apart)) {
            return null;
        }

        return PermissionSetRules::apartOf($apart);
    }
}
