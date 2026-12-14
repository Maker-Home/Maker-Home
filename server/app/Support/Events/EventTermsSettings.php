<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The three settings that give an event its terms for registering and canceling (docs/design.md EVT-3,
 * EVT-7; proposal N3 of the plan): how many hours before its first meeting a person may cancel for a full
 * refund, the cancellation fee after that, in whole percent of what was paid, which starts at all of it, and how many hours before
 * its first meeting registration closes, which starts at the start.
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
        ];
    }
}
