<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\SettingType;
use App\Support\Agreements\AgreementsSettings;
use App\Support\SettingDeclaration;

/**
 * The settings of the access decision (docs/design.md AGE-5, MIG-24, ACC-2 steps 5 and 6): how long before
 * a check a guardian's allowed scan at the same area still counts as their being present; and the day from
 * which a member whose record came from the import is asked, at doors and tools, for the agreements a place
 * requires, empty to start, so everyone is asked. Before that day such a member in good standing is not
 * refused for an agreement.
 * And how long after their last allowed scan in the building a person stays on the roster of who is in the
 * building (HW-10, R592). And the longest an event keeps a door unlocked by itself (EVT-39).
 */
final readonly class AccessSettings
{
    /** How many seconds before a check a guardian's allowed scan still counts as their being present. */
    public const string GUARDIAN_PRESENCE_SECONDS = 'guardianPresenceSeconds';

    /** How many seconds after their last allowed scan in the building a person stays on the roster of who is in it. */
    public const string BUILDING_PRESENCE_SECONDS = 'buildingPresenceSeconds';

    /** The day, `Y-m-d` on the organization's days, from which a member who came from the import is asked, at doors and tools, for the agreements a place requires; empty for every day. */
    public const string IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM = 'importedMembersAgreementsAskedFrom';

    /** The longest an event keeps a door unlocked by itself, in seconds: a longer time is refused at its save. */
    public const string DOOR_UNLOCK_MAX_SECONDS = 'doorUnlockMaxSeconds';

    /** The default: a quarter of an hour. */
    public const int DEFAULT_GUARDIAN_PRESENCE_SECONDS = 900;

    /** The fewest seconds: a minute. */
    public const int FEWEST_GUARDIAN_PRESENCE_SECONDS = 60;

    /** The most seconds: four hours. */
    public const int MOST_GUARDIAN_PRESENCE_SECONDS = 14400;

    /** The default of the roster: four hours (R592). */
    public const int DEFAULT_BUILDING_PRESENCE_SECONDS = 14400;

    /** The fewest seconds on the roster: a quarter of an hour. */
    public const int FEWEST_BUILDING_PRESENCE_SECONDS = 900;

    /** The most seconds on the roster: a day. */
    public const int MOST_BUILDING_PRESENCE_SECONDS = 86400;

    /** The default of the longest a door is kept unlocked: eight hours. */
    public const int DEFAULT_DOOR_UNLOCK_MAX_SECONDS = 28800;

    /** The fewest seconds of the longest a door is kept unlocked: a minute, the shortest time a door is kept unlocked. */
    public const int FEWEST_DOOR_UNLOCK_MAX_SECONDS = 60;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::GUARDIAN_PRESENCE_SECONDS, SettingType::Integer, self::DEFAULT_GUARDIAN_PRESENCE_SECONDS),
            new SettingDeclaration(self::IMPORTED_MEMBERS_AGREEMENTS_ASKED_FROM, SettingType::Text, ''),
            new SettingDeclaration(self::BUILDING_PRESENCE_SECONDS, SettingType::Integer, self::DEFAULT_BUILDING_PRESENCE_SECONDS),
            new SettingDeclaration(self::DOOR_UNLOCK_MAX_SECONDS, SettingType::Integer, self::DEFAULT_DOOR_UNLOCK_MAX_SECONDS),
        ];
    }

    /**
     * What is wrong with a value of the day imported members are asked for the agreements from; null when
     * nothing is. It is a day written `Y-m-d`, or empty.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     */
    public static function importedAgreementsDayProblem(string|int|bool|array $value): ?string
    {
        return is_string($value) && ($value === '' || AgreementsSettings::isDay($value)) ? null : 'A day written Y-m-d, or empty for none.';
    }
}
