<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;
use App\Support\Settings\SettingChecks;

/**
 * The settings of memberships (docs/design.md MEM-24): the limit on the first term's start, the days after a
 * new member's first day of cover on which the first term of a plan that names a program starts anyway, where
 * they have not completed the program by then; 0 for none, so the term waits for the program alone.
 */
final readonly class MembershipSettings
{
    /** The days from the first day of cover after which a first term that waits for a program starts anyway; 0 for no limit. */
    public const string FIRST_TERM_STARTS_WITHIN_DAYS = 'firstTermStartsWithinDays';

    /** The default: sixty days. */
    public const int DEFAULT_FIRST_TERM_STARTS_WITHIN_DAYS = 60;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::FIRST_TERM_STARTS_WITHIN_DAYS, SettingType::Integer, self::DEFAULT_FIRST_TERM_STARTS_WITHIN_DAYS),
        ];
    }

    /**
     * The check of each setting beyond its type, by the setting's name.
     *
     * @return array<string, \Closure(string|int|bool|array<array-key, mixed>): ?string>
     */
    public static function checks(): array
    {
        return [
            self::FIRST_TERM_STARTS_WITHIN_DAYS => SettingChecks::between(0, 365),
        ];
    }
}
