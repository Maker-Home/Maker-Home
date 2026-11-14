<?php

declare(strict_types=1);

namespace App\Http\Requests\Roles;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use App\Support\Permissions\AreaLevels;
use App\Support\Permissions\LevelPermissions;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Validator;

/**
 * What a role's form request reads (docs/design.md PRM-2, PRM-3): the name, a level in each of the eight
 * areas, and the permissions apart, each a key of the catalogue that stands apart from the levels. A
 * permission sent twice is carried once.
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
        $rules = [];
        foreach (Area::cases() as $area) {
            $rules['levels.'.$area->value] = [$presence, Rule::enum(Level::class)];
        }

        return $rules;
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
            foreach (array_values($apart) as $index => $key) {
                $permission = is_string($key) ? Permission::tryFrom($key) : null;
                if ($permission !== null && ! LevelPermissions::standsApart($permission)) {
                    $validator->errors()->add("permissionsApart.{$index}", 'This permission sits at a level, so a role holds it by its level.');
                }
            }
        }];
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
        $read = [];
        foreach (Area::cases() as $area) {
            $read[$area->value] = Level::from((string) $levels[$area->value]);
        }

        return new AreaLevels($read);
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
        $keys = array_map('strval', $apart);

        return array_values(array_filter(Permission::cases(), static fn (Permission $permission): bool => in_array($permission->value, $keys, true)));
    }
}
