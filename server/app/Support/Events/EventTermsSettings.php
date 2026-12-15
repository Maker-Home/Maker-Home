<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The four settings that give an event its terms for registering and canceling (docs/design.md EVT-3,
 * EVT-7, EVT-44; proposal N3 of the plan): how many hours before its first meeting a person may cancel for a full
 * refund, the cancellation fee after that, in whole percent of what was paid, which starts at all of it, how many hours before
 * its first meeting registration closes, which starts at the start, and until how many hours before it a person
 * changes the pricing level of their own registration, which starts at no change.
 */
final readonly class EventTermsSettings
{
    /** The hours before an event's first meeting until which a cancel gives back everything. */
    public const string CANCEL_HOURS_BEFORE = 'eventCancelHoursBefore';

    /** The default hours. */
    public const int DEFAULT_CANCEL_HOURS_BEFORE = 24;

    /** The cancellation fee after that: the share of what was paid that a cancel keeps, in whole percent from 0 to 100. */
    public const string CANCELLATION_FEE_PERCENT = 'eventCancellationFeePercent';

    /** The default fee: all of it, so nothing is given back after the deadline. */
    public const int DEFAULT_CANCELLATION_FEE_PERCENT = 100;

    /** The hours before an event's first meeting at which registration closes. */
    public const string REGISTRATION_CLOSES_HOURS_BEFORE = 'eventRegistrationClosesHoursBefore';

    /** The default hours: none, so registration closes when the event starts. */
    public const int DEFAULT_REGISTRATION_CLOSES_HOURS_BEFORE = 0;

    /** The hours before an event's first meeting until which a person changes the pricing level of their own registration. */
    public const string PRICING_LEVEL_CHANGE_HOURS_BEFORE = 'eventPricingLevelChangeHoursBefore';

    /** The value that says a person changes no pricing level: a setting holds no null, so -1 stands for none. */
    public const int NO_PRICING_LEVEL_CHANGE = -1;

    /** The most hours: a year. */
    public const int MOST_PRICING_LEVEL_CHANGE_HOURS = 8760;

    /**
     * The hours a stored value of the pricing level change setting says.
     *
     * @param  int  $stored  The setting's value.
     * @return ?int The hours; null where a person changes no pricing level.
     */
    public static function pricingLevelChangeHours(int $stored): ?int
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
            new SettingDeclaration(self::CANCEL_HOURS_BEFORE, SettingType::Integer, self::DEFAULT_CANCEL_HOURS_BEFORE),
            new SettingDeclaration(self::CANCELLATION_FEE_PERCENT, SettingType::Integer, self::DEFAULT_CANCELLATION_FEE_PERCENT),
            new SettingDeclaration(self::REGISTRATION_CLOSES_HOURS_BEFORE, SettingType::Integer, self::DEFAULT_REGISTRATION_CLOSES_HOURS_BEFORE),
            new SettingDeclaration(self::PRICING_LEVEL_CHANGE_HOURS_BEFORE, SettingType::Integer, self::NO_PRICING_LEVEL_CHANGE),
        ];
    }
}
