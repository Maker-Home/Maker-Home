<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The five settings that give a session its terms for registering and canceling (EVT-3,
 * EVT-7, EVT-44): how many seconds before it starts a person may cancel for a full
 * refund, the cancellation fee after that, in whole percent of what was paid, which starts at all of it, whether
 * a cancel after that keeps the materials fee whole, which starts at no, how many seconds before it starts
 * registration closes, which starts at the start, and until how many seconds before it a person changes the
 * pricing level of their own registration, which starts at no change.
 */
final readonly class SessionTermsSettings
{
    /** The seconds before a session starts until which a cancel gives back everything. */
    public const string CANCEL_SECONDS_BEFORE = 'sessionCancelSecondsBefore';

    /** The default seconds. */
    public const int DEFAULT_CANCEL_SECONDS_BEFORE = 86_400;

    /** The cancellation fee after that: the share of what was paid that a cancel keeps, in whole percent from 0 to 100. */
    public const string CANCELLATION_FEE_PERCENT = 'sessionCancellationFeePercent';

    /** The default fee: all of it, so nothing is given back after the deadline. */
    public const int DEFAULT_CANCELLATION_FEE_PERCENT = 100;

    /** Whether a person's cancel after the full-refund deadline keeps the materials fee whole. */
    public const string KEEPS_MATERIALS_FEE = 'sessionKeepsMaterialsFee';

    /** The default: no, so the materials fee is given back less the cancellation fee. */
    public const bool DEFAULT_KEEPS_MATERIALS_FEE = false;

    /** The seconds before a session starts at which registration closes. */
    public const string REGISTRATION_CLOSES_SECONDS_BEFORE = 'sessionRegistrationClosesSecondsBefore';

    /** The default seconds: none, so registration closes when the session starts. */
    public const int DEFAULT_REGISTRATION_CLOSES_SECONDS_BEFORE = 0;

    /** The seconds before a session starts until which a person changes the pricing level of their own registration. */
    public const string PRICING_LEVEL_CHANGE_SECONDS_BEFORE = 'sessionPricingLevelChangeSecondsBefore';

    /** The value that says a person changes no pricing level: a setting holds no null, so -1 stands for none. */
    public const int NO_PRICING_LEVEL_CHANGE = -1;

    /** The most seconds: a year of 365 days. */
    public const int MOST_PRICING_LEVEL_CHANGE_SECONDS = 31_536_000;

    /**
     * The seconds a stored value of the pricing level change setting says.
     *
     * @param  int  $stored  The setting's value.
     * @return ?int The seconds; null where a person changes no pricing level.
     */
    public static function pricingLevelChangeSeconds(int $stored): ?int
    {
        return $stored < 0 ? null : $stored;
    }

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::CANCEL_SECONDS_BEFORE, SettingType::Integer, self::DEFAULT_CANCEL_SECONDS_BEFORE),
            new SettingDeclaration(self::CANCELLATION_FEE_PERCENT, SettingType::Integer, self::DEFAULT_CANCELLATION_FEE_PERCENT),
            new SettingDeclaration(self::KEEPS_MATERIALS_FEE, SettingType::Boolean, self::DEFAULT_KEEPS_MATERIALS_FEE),
            new SettingDeclaration(self::REGISTRATION_CLOSES_SECONDS_BEFORE, SettingType::Integer, self::DEFAULT_REGISTRATION_CLOSES_SECONDS_BEFORE),
            new SettingDeclaration(self::PRICING_LEVEL_CHANGE_SECONDS_BEFORE, SettingType::Integer, self::NO_PRICING_LEVEL_CHANGE),
        ];
    }
}
