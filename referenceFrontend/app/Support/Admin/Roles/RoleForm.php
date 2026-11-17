<?php

declare(strict_types=1);

namespace App\Support\Admin\Roles;

use App\ApiClient\Area;
use App\ApiClient\Level;
use App\ApiClient\PermissionKey;
use App\ApiClient\RoleLevels;
use App\ApiClient\RoleLevelsInput;
use App\ApiClient\UnexpectedAnswer;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\Request;

/**
 * The role form's levels as the API takes them (docs/design.md PRM-3): one level for each area, chosen
 * from the four the catalogue names. The form offers only those, so a level that is missing or not one
 * of them was not sent from the form, and is refused here as malformed, naming its field.
 */
final class RoleForm
{
    /** The form's field that holds a level for each area, by the area's key. */
    public const string LEVELS = 'levels';

    /** The form's field that holds the permissions that stand apart, ticked. */
    public const string APART = 'permissionsApart';

    /**
     * Whether the role has all permissions: it carries the global admin permission, which the server
     * answers as every permission whatever the role's levels (docs/design.md D295). The page then shows
     * that, and offers no level or other extra permission for change, since none of them would narrow it.
     *
     * @param  list<string>  $permissionsApart  The keys of the permissions apart the role carries.
     */
    public static function hasAllPermissions(array $permissionsApart): bool
    {
        return in_array(PermissionKey::SystemGlobalAdmin->value, $permissionsApart, true);
    }

    /**
     * The levels the form sent.
     *
     * @param  Request  $request  The form.
     */
    public static function levels(Request $request): RoleLevelsInput|ShownRefusal
    {
        $sent = FormInput::named($request, self::LEVELS);
        $levels = [];
        foreach (Area::cases() as $area) {
            $level = Level::tryFrom($sent[$area->value] ?? '');
            if ($level === null) {
                return new ShownRefusal('malformed', 'Choose a level for each area.', [self::LEVELS.'.'.$area->value => 'Choose one of the levels.']);
            }
            $levels[$area->value] = $level;
        }

        return new RoleLevelsInput(
            members: $levels[Area::Members->value],
            money: $levels[Area::Money->value],
            events: $levels[Area::Events->value],
            certifications: $levels[Area::Certifications->value],
            access: $levels[Area::Access->value],
            messages: $levels[Area::Messages->value],
            reports: $levels[Area::Reports->value],
            system: $levels[Area::System->value],
        );
    }

    /**
     * What the role form cannot draw: the first area whose level the client does not know, which the form
     * would otherwise show as no choice and save as none.
     *
     * @param  RoleLevels  $levels  The role's levels.
     * @return ?UnexpectedAnswer Null when the client knows every level.
     */
    public static function unknownLevel(RoleLevels $levels): ?UnexpectedAnswer
    {
        foreach (Area::cases() as $area) {
            $level = self::levelIn($levels, $area);
            if (Level::tryFrom($level) === null) {
                return new UnexpectedAnswer("The role's level in {$area->value} is '{$level}', which the role form does not know.");
            }
        }

        return null;
    }

    /**
     * The level a role has in one area.
     *
     * @param  RoleLevels  $levels  The role's levels.
     * @param  Area  $area  The area.
     * @return string The level's value, or the value as the API gave it where the client does not know it.
     */
    public static function levelIn(RoleLevels $levels, Area $area): string
    {
        $level = match ($area) {
            Area::Members => $levels->members,
            Area::Money => $levels->money,
            Area::Events => $levels->events,
            Area::Certifications => $levels->certifications,
            Area::Access => $levels->access,
            Area::Messages => $levels->messages,
            Area::Reports => $levels->reports,
            Area::System => $levels->system,
        };

        return $level instanceof Level ? $level->value : $level;
    }
}
