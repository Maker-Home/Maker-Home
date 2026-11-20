<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of an admin's extension of a membership's grace (docs/design.md PAY-26): the most days from
 * today an extension may run, so that no extension lets a member in for long with nothing paid.
 */
final readonly class GraceExtensionSettings
{
    /** The most days from today the last day of an extended grace may be. */
    public const string MOST_DAYS = 'graceExtensionMostDays';

    /** The default: ninety days. */
    public const int DEFAULT_MOST_DAYS = 90;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::MOST_DAYS, SettingType::Integer, self::DEFAULT_MOST_DAYS),
        ];
    }
}
