<?php

declare(strict_types=1);

namespace App\Support\Access;

use App\Enums\SettingType;
use App\Support\Agreements\AgreementsSettings;
use App\Support\SettingDeclaration;

/**
 * The settings of the access decision (docs/design.md AGE-5, MIG-24, ACC-2 steps 5 and 6): how long before
 * a check a guardian's allowed scan at the same area still counts as their being present; and the day from
 * which a member whose record came from the import is asked for the waiver at doors and tools, empty to
 * start, so everyone is asked. Before that day such a member in good standing is not refused for the waiver.
 */
final readonly class AccessSettings
{
    /** How many seconds before a check a guardian's allowed scan still counts as their being present. */
    public const string GUARDIAN_PRESENCE_SECONDS = 'guardianPresenceSeconds';

    /** The day, `Y-m-d` on the organization's days, from which a member who came from the import is asked for the waiver at doors and tools; empty for every day. */
    public const string IMPORTED_MEMBERS_WAIVER_ASKED_FROM = 'importedMembersWaiverAskedFrom';

    /** The default: a quarter of an hour. */
    public const int DEFAULT_GUARDIAN_PRESENCE_SECONDS = 900;

    /** The fewest seconds: a minute. */
    public const int FEWEST_GUARDIAN_PRESENCE_SECONDS = 60;

    /** The most seconds: four hours. */
    public const int MOST_GUARDIAN_PRESENCE_SECONDS = 14400;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::GUARDIAN_PRESENCE_SECONDS, SettingType::Integer, self::DEFAULT_GUARDIAN_PRESENCE_SECONDS),
            new SettingDeclaration(self::IMPORTED_MEMBERS_WAIVER_ASKED_FROM, SettingType::Text, ''),
        ];
    }

    /**
     * What is wrong with a value of the day imported members are asked for the waiver from; null when
     * nothing is. It is a day written `Y-m-d`, or empty.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     */
    public static function importedWaiverDayProblem(string|int|bool|array $value): ?string
    {
        return is_string($value) && ($value === '' || AgreementsSettings::isDay($value)) ? null : 'A day written Y-m-d, or empty for none.';
    }
}
