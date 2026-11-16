<?php

declare(strict_types=1);

namespace App\Support\Joining;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The settings of joining online (docs/design.md MEM-4, D224, P12): how long a membership's purchase may
 * be paid for, and how many joins one caller may start in a minute, whatever each one answers, which holds
 * how many addresses one caller can try.
 */
final readonly class JoiningSettings
{
    /** The seconds a membership's purchase stays payable once it is started. */
    public const string PURCHASE_SECONDS = 'membershipPurchaseSeconds';

    /** How many joins one caller may start in a minute. */
    public const string PURCHASES_PER_MINUTE = 'membershipPurchasesPerMinute';

    /** The seconds until the setting is changed: two hours. */
    public const int DEFAULT_PURCHASE_SECONDS = 7200;

    /** The joins a minute until the setting is changed. */
    public const int DEFAULT_PURCHASES_PER_MINUTE = 3;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::PURCHASE_SECONDS, SettingType::Integer, self::DEFAULT_PURCHASE_SECONDS),
            new SettingDeclaration(self::PURCHASES_PER_MINUTE, SettingType::Integer, self::DEFAULT_PURCHASES_PER_MINUTE),
        ];
    }
}
