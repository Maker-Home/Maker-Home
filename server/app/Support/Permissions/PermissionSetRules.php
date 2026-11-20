<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Enums\Catalogue\Area;
use App\Enums\Catalogue\Level;
use App\Enums\Catalogue\Permission;
use Illuminate\Validation\Rule;

/**
 * The one writer's rules of a set of permissions, a role's or a certification's (docs/design.md PRM-2,
 * PRM-3, PRM-7): the levels are the catalogue's, one for each of its areas; each permission apart is one
 * that stands apart, so one that sits at a level is refused there, since the set holds it by its level;
 * and whether a change raises what the source gives, by a higher level in any area or one more
 * permission apart. A role's form requests, the roles' service and the setting of what a certification
 * carries all read them here.
 */
final class PermissionSetRules
{
    /**
     * The rules of the levels: each area's level, required as the presence says whenever the levels are sent.
     *
     * @param  string  $presence  How the areas must be there: `required`, or `required_with:levels`.
     * @return array<string, list<mixed>>
     */
    public static function levelRules(string $presence): array
    {
        $rules = [];
        foreach (Area::cases() as $area) {
            $rules['levels.'.$area->value] = [$presence, Rule::enum(Level::class)];
        }

        return $rules;
    }

    /**
     * The fields of the permissions apart sent that sit at a level, each by its place in the list.
     *
     * @param  array<mixed>  $apart  The permissions apart as they arrived: a list of keys, checked by the rules.
     * @param  string  $holder  What holds them, for the words: `a role` or `a certification`.
     * @return array<string, string> Each failing field with its words.
     */
    public static function apartAtALevel(array $apart, string $holder): array
    {
        $failing = [];
        foreach (array_values($apart) as $index => $key) {
            $permission = is_string($key) ? Permission::tryFrom($key) : null;
            if ($permission !== null && ! LevelPermissions::standsApart($permission)) {
                $failing["permissionsApart.{$index}"] = "This permission sits at a level, so {$holder} holds it by its level.";
            }
        }

        return $failing;
    }

    /**
     * The levels as checked input holds them.
     *
     * @param  array<mixed>  $levels  The checked levels, one for each area.
     */
    public static function levelsOf(array $levels): AreaLevels
    {
        $read = [];
        foreach (Area::cases() as $area) {
            $read[$area->value] = Level::from((string) $levels[$area->value]);
        }

        return new AreaLevels($read);
    }

    /**
     * The permissions apart as checked input holds them, each once, in the catalogue's order.
     *
     * @param  array<mixed>  $apart  The checked keys.
     * @return list<Permission>
     */
    public static function apartOf(array $apart): array
    {
        $keys = array_map('strval', $apart);

        return array_values(array_filter(Permission::cases(), static fn (Permission $permission): bool => in_array($permission->value, $keys, true)));
    }

    /**
     * Whether a change raises what a source gives: a higher level in any area, or a permission apart it
     * does not carry now.
     *
     * @param  AreaLevels  $now  Its levels as stored.
     * @param  list<Permission>  $carried  The permissions apart it carries now.
     * @param  ?AreaLevels  $levels  The levels asked for, if any.
     * @param  ?list<Permission>  $permissionsApart  The permissions apart asked for, if any.
     */
    public static function raises(AreaLevels $now, array $carried, ?AreaLevels $levels, ?array $permissionsApart): bool
    {
        if ($levels !== null) {
            foreach (Area::cases() as $area) {
                if (! $now->of($area)->includes($levels->of($area))) {
                    return true;
                }
            }
        }

        return $permissionsApart !== null && array_diff(
            array_map(static fn (Permission $permission): string => $permission->value, $permissionsApart),
            array_map(static fn (Permission $permission): string => $permission->value, $carried),
        ) !== [];
    }
}
