<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\Enums\SettingType;
use App\Services\Sessions\SessionRanges;
use App\Support\Registrations\RegistrationSettings;
use App\Support\SettingDeclaration;

/**
 * The events part's settings (docs/design.md EVT-6, EVT-9, INS-2, EVT-11): at how many seats left an
 * event's seats stand as few; from how many minutes before a session starts a check-in and Start session
 * are taken without a word, and whether one earlier is refused outright rather than warned of; and how
 * many days after a session ends its instructors' reach over it ends where its attendance is
 * not submitted, which is more than the days after which its attendance is due, so its instructors are
 * told while they can still submit it; and how many days ahead a recurrence that never ends keeps its
 * events made (EVT-15).
 */
final readonly class SessionSettings
{
    /** At this many seats left or fewer, and more than none, a session's seats stand as few. */
    public const string FEW_SEATS = 'sessionFewSeats';

    /** The default: three. */
    public const int DEFAULT_FEW_SEATS = 3;

    /** From how many minutes before a session starts a check-in and Start session are taken without a word, 1 at least (EVT-9, INS-2). */
    public const string EARLY_CHECK_IN_MINUTES = 'sessionEarlyCheckInMinutes';

    /** The default: an hour. */
    public const int DEFAULT_EARLY_CHECK_IN_MINUTES = 60;

    /** Whether a check-in or Start session earlier than that is refused outright, rather than warned of and taken once confirmed. */
    public const string EARLY_CHECK_IN_REFUSED = 'sessionEarlyCheckInRefused';

    /** How many days after a session ends its instructors' reach over it ends, where its attendance is not submitted: 1 at least, and more than the days after which attendance is due (EVT-11). */
    public const string INSTRUCTOR_DAYS_AFTER_END = 'sessionInstructorDaysAfterEnd';

    /** The default: three days. */
    public const int DEFAULT_INSTRUCTOR_DAYS_AFTER_END = 3;

    /** How many days ahead of today, where the organization is, a recurrence that never ends keeps its sessions made, 30 to 366 (EVT-15). */
    public const string RECURRENCE_DAYS_AHEAD = 'sessionRecurrenceDaysAhead';

    /** The default: a year. */
    public const int DEFAULT_RECURRENCE_DAYS_AHEAD = 365;

    /** The fewest days ahead the setting takes. */
    public const int FEWEST_RECURRENCE_DAYS_AHEAD = 30;

    /**
     * The most days ahead the setting takes, a year with a leap day: a run kept made ahead then holds at most
     * 366 sessions that have not started, on which the most sessions one range changes rests
     * ({@see SessionRanges::MOST_EVENTS}).
     */
    public const int MOST_RECURRENCE_DAYS_AHEAD = 366;

    /**
     * The lock every writer of these days and of the days attendance is due takes before its check, so
     * the two are never changed past each other at once.
     */
    public const string ATTENDANCE_DAYS_LOCK = 'sessionSettings.attendanceDays';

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
            new SettingDeclaration(self::RECURRENCE_DAYS_AHEAD, SettingType::Integer, self::DEFAULT_RECURRENCE_DAYS_AHEAD),
        ];
    }

    /**
     * What is wrong with a value of the days after which instructors reach a class no more, or null: a
     * whole number of at least 1, above the days after which its attendance is due as stored now. Were it
     * not, the one notice that attendance is due would come once no instructor could submit it, and tell
     * nobody.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     * @param  \Closure(): int  $dueDays  The days after which attendance is due, as stored now, read when the value is checked.
     */
    public static function instructorDaysProblem(string|int|bool|array $value, \Closure $dueDays): ?string
    {
        if (! is_int($value) || $value < 1) {
            return 'This setting is a whole number of at least 1.';
        }

        return $value > $dueDays() ? null : 'The days after a class that its instructors can take attendance are more than the days after which attendance is due, '.RegistrationSettings::ATTENDANCE_DUE_DAYS.', which is '.$dueDays().'.';
    }
}
