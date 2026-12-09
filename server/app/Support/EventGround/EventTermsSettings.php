<?php

declare(strict_types=1);

namespace App\Support\EventGround;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The three settings that give an event its terms for registering and canceling (docs/design.md EVT-3,
 * EVT-7; proposal N3 of the plan): how many hours before its first meeting a person may cancel for a full
 * refund, the share given back after that, in whole percent, which starts at none, and how many hours before
 * its first meeting registration closes, which starts at the start.
 */
final readonly class EventTermsSettings
{
    /** The hours before an event's first meeting until which a cancel gives back everything. */
    public const string CANCEL_HOURS_BEFORE = 'eventCancelHoursBefore';

    /** The default hours. */
    public const int DEFAULT_CANCEL_HOURS_BEFORE = 24;

    /** The share of what was paid a cancel after that gives back, in whole percent from 0 to 100. */
    public const string REFUND_AFTER_DEADLINE = 'eventRefundAfterDeadline';

    /** The default share: none. */
    public const int DEFAULT_REFUND_AFTER_DEADLINE = 0;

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
            new SettingDeclaration(self::REFUND_AFTER_DEADLINE, SettingType::Integer, self::DEFAULT_REFUND_AFTER_DEADLINE),
            new SettingDeclaration(self::REGISTRATION_CLOSES_HOURS_BEFORE, SettingType::Integer, self::DEFAULT_REGISTRATION_CLOSES_HOURS_BEFORE),
        ];
    }
}
