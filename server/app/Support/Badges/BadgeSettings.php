<?php

declare(strict_types=1);

namespace App\Support\Badges;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;
use App\Support\Settings\SettingChecks;

/**
 * The settings the badges part reads (docs/design.md ACC-26): how many phones one person may have
 * enrolled for the badge at once, revoked ones not counted.
 */
final class BadgeSettings
{
    /** How many phones a person may have enrolled at once. */
    public const string ENROLLMENT_LIMIT = 'badgeEnrollmentLimit';

    /** The setting's default. */
    private const int ENROLLMENT_LIMIT_DEFAULT = 5;

    /** Its least value. */
    private const int ENROLLMENT_LIMIT_LEAST = 1;

    /** Its greatest value. */
    private const int ENROLLMENT_LIMIT_GREATEST = 20;

    /**
     * The settings the part declares.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [new SettingDeclaration(self::ENROLLMENT_LIMIT, SettingType::Integer, self::ENROLLMENT_LIMIT_DEFAULT)];
    }

    /**
     * What each setting must be beyond its type, by name.
     *
     * @return array<string, \Closure(string|int|bool|array<array-key, mixed>): ?string>
     */
    public static function checks(): array
    {
        return [self::ENROLLMENT_LIMIT => SettingChecks::between(self::ENROLLMENT_LIMIT_LEAST, self::ENROLLMENT_LIMIT_GREATEST)];
    }
}
