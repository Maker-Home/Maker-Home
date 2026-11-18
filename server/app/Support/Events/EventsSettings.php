<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\SettingType;
use App\Support\SettingDeclaration;

/**
 * The events part's settings (docs/design.md EVT-6, EVT-9, INS-2, EVT-11): at how many seats left an
 * event's seats stand as few; from how many minutes before a meeting starts a check-in and Start class
 * are taken without a word, and whether one earlier is refused outright rather than warned of; and how
 * many days after a class's last meeting ends its instructors' reach over it ends where its attendance is
 * not submitted.
 */
final readonly class EventsSettings
{
    /** At this many seats left or fewer, and more than none, an event's seats stand as few. */
    public const string FEW_SEATS = 'eventFewSeats';

    /** The default: three. */
    public const int DEFAULT_FEW_SEATS = 3;

    /** From how many minutes before a meeting starts a check-in and Start class are taken without a word, 1 at least (EVT-9, INS-2). */
    public const string EARLY_CHECK_IN_MINUTES = 'eventEarlyCheckInMinutes';

    /** The default: an hour. */
    public const int DEFAULT_EARLY_CHECK_IN_MINUTES = 60;

    /** Whether a check-in or Start class earlier than that is refused outright, rather than warned of and taken once confirmed. */
    public const string EARLY_CHECK_IN_REFUSED = 'eventEarlyCheckInRefused';

    /** How many days after a class's last meeting ends its instructors' reach over it ends, where its attendance is not submitted, 1 at least (EVT-11). */
    public const string INSTRUCTOR_DAYS_AFTER_END = 'eventInstructorDaysAfterEnd';

    /** The default: three days. */
    public const int DEFAULT_INSTRUCTOR_DAYS_AFTER_END = 3;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::FEW_SEATS, SettingType::Integer, self::DEFAULT_FEW_SEATS),
            new SettingDeclaration(self::EARLY_CHECK_IN_MINUTES, SettingType::Integer, self::DEFAULT_EARLY_CHECK_IN_MINUTES),
            new SettingDeclaration(self::EARLY_CHECK_IN_REFUSED, SettingType::Boolean, false),
            new SettingDeclaration(self::INSTRUCTOR_DAYS_AFTER_END, SettingType::Integer, self::DEFAULT_INSTRUCTOR_DAYS_AFTER_END),
        ];
    }
}
