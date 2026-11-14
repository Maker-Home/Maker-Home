<?php

declare(strict_types=1);

namespace App\Support\Admin\Roles;

use App\ApiClient\Area;
use App\ApiClient\Level;
use App\ApiClient\RoleLevels;
use App\ApiClient\RoleLevelsInput;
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
