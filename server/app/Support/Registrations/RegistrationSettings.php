<?php

declare(strict_types=1);

namespace App\Support\Registrations;

use App\Enums\SettingType;
use App\Support\Sessions\SessionSettings;
use App\Support\SettingDeclaration;

/**
 * The registrations part's settings (docs/design.md EVT-12, EVT-6, SEC-13): how long a seat is held while
 * its purchase is paid, how many free seats at one session one caller's address is given in a day, and, for
 * buyers not signed in, how many seats one address holds at one session at a time and how many of its holds
 * there may lapse in a day with no checkout begun. How many days after a session ends its
 * attendance is due (EVT-24), fewer than the days its instructors reach it (EVT-11). How long a walk-in code is good for (EVT-40). How many hours a person whose prerequisite class was not passed has to register for another session of its program before the later session is canceled (CERT-5). Whether a person registered by someone else is sent their own link to what they still have to sign, and whether, and how long before a class, a person registered who has something still to sign is reminded of it (AGR-5).
 */
final readonly class RegistrationSettings
{
    /** How many seconds a seat is held while its purchase is paid (EVT-6). */
    public const string SEAT_HOLD_SECONDS = 'sessionSeatHoldSeconds';

    /** How many free seats at one session one caller's address is given in a day (SEC-13). */
    public const string FREE_SEATS_PER_ADDRESS = 'freeSeatsPerAddress';

    /** How many seats at one session the open purchases of one caller's address not signed in hold at once (SEC-13). */
    public const string SEATS_HELD_PER_ADDRESS = 'sessionSeatsHeldPerAddress';

    /** How many holds at one session from one caller's address may lapse in a day with no checkout begun (SEC-13). */
    public const string HOLDS_LAPSED_PER_ADDRESS = 'sessionHoldsLapsedPerAddress';

    /** How many seconds a seat offered from a waitlist is held for the place it is offered to (EVT-31, question 47). */
    public const string WAITLIST_OFFER_SECONDS = 'sessionWaitlistOfferSeconds';

    /** How many seconds before registration closes a seat freed is offered to every place on the waitlist together (EVT-31). */
    public const string WAITLIST_TOGETHER_SECONDS = 'sessionWaitlistTogetherSeconds';

    /** How many seconds before an offer runs out its reminder is sent (EVT-31). */
    public const string WAITLIST_REMINDER_SECONDS = 'sessionWaitlistReminderSeconds';

    /** How many places not ended one caller's address holds on one session's waitlist (SEC-13). */
    public const string WAITLIST_ENTRIES_PER_ADDRESS = 'sessionWaitlistEntriesPerAddress';

    /** How many seconds a walk-in code is good for once made (EVT-40). */
    public const string WALK_IN_CODE_SECONDS = 'walkInCodeSeconds';

    /** The default seconds a walk-in code is good for: ten minutes. */
    public const int DEFAULT_WALK_IN_CODE_SECONDS = 600;

    /** How many seconds a signature request's code, shown on the instructor's card, is good for once made, 60 at least (AGR-6). */
    public const string SIGNATURE_REQUEST_CODE_SECONDS = 'signatureRequestCodeSeconds';

    /** The default seconds a signature request's code is good for: ten minutes. */
    public const int DEFAULT_SIGNATURE_REQUEST_CODE_SECONDS = 600;

    /** The fewest seconds a signature request's code is good for. */
    public const int LEAST_SIGNATURE_REQUEST_CODE_SECONDS = 60;

    /** How many signature requests by email one person is sent, 1 at least: for one check-in, not counting those to a parent or guardian (AGR-6), and for one agreement in 24 hours at onboarding (MEM-22). */
    public const string SIGNATURE_REQUEST_EMAILS_PER_PERSON = 'signatureRequestEmailsPerPerson';

    /** How many signature requests by email one class sends in an hour, those to a parent or guardian among them, 1 at least (AGR-6). */
    public const string SIGNATURE_REQUEST_EMAILS_PER_EVENT_PER_HOUR = 'signatureRequestEmailsPerSessionPerHour';

    /** How many signature requests by email one admin sends in an hour for people at onboarding, 1 at least (MEM-22, SEC-14). */
    public const string SIGNATURE_REQUEST_EMAILS_PER_MAKER_PER_HOUR = 'signatureRequestEmailsPerMakerPerHour';

    /** How many days after a session ends its attendance is due, 1 at least (EVT-24). */
    public const string ATTENDANCE_DUE_DAYS = 'sessionAttendanceDueDays';

    /** The default days after a session ends by which attendance is due. */
    public const int DEFAULT_ATTENDANCE_DUE_DAYS = 2;

    /**
     * Whether a person registered who has something still to sign is sent their own link when someone else
     * registered them, and reminded before the session (AGR-5, NTF-4). While it is off neither is sent. The
     * confirmation's own lines of what is still to sign are drawn whatever it says.
     */
    public const string SIGN_REMINDERS_ENABLED = 'sessionSignRemindersEnabled';

    /** The default: on, so a person registered learns what they still have to sign before they come. */
    public const bool DEFAULT_SIGN_REMINDERS_ENABLED = true;

    /** How many seconds before a session starts a person registered who has something still to sign is reminded (AGR-5). */
    public const string SIGN_REMINDER_SECONDS = 'sessionSignReminderSeconds';

    /** The default seconds before the session starts the reminder goes: one day. */
    public const int DEFAULT_SIGN_REMINDER_SECONDS = 86_400;

    /** The fewest seconds before the session starts the reminder goes: one hour. */
    public const int LEAST_SIGN_REMINDER_SECONDS = 3_600;

    /**
     * How many hours a person has, from the moment the attendance of an earlier session they did not complete
     * is submitted, to register for another session of its program before the later registration that rested
     * on it is canceled (CERT-5): 0 at least.
     */
    public const string PREREQUISITE_WINDOW_HOURS = 'prerequisiteRegisterWindowHours';

    /** The default hours to register for another class of a prerequisite program: one day. */
    public const int DEFAULT_PREREQUISITE_WINDOW_HOURS = 24;

    /** The default seats one address holds at one session at a time. */
    public const int DEFAULT_SEATS_HELD_PER_ADDRESS = 9;

    /**
     * How many days after a session ends its people and its instructors may still write about a
     * registration (EVT-46): at least 1.
     */
    public const string MESSAGE_DAYS_AFTER_END = 'sessionMessageDaysAfterEnd';

    /** The days after a session ends that messages may be written, until the setting is changed. */
    public const int DEFAULT_MESSAGE_DAYS_AFTER_END = 30;

    /** The most messages written about the registrations of one class in an hour, all writers together (EVT-46, P12). */
    public const string MESSAGES_PER_EVENT_PER_HOUR = 'sessionMessagesPerSessionPerHour';

    /** The default holds one address may let lapse at one session in a day. */
    public const int DEFAULT_HOLDS_LAPSED_PER_ADDRESS = 5;

    /** The default seconds a seat is held: ten minutes. */
    public const int DEFAULT_SEAT_HOLD_SECONDS = 600;

    /** The default free seats at one session for one address in a day. */
    public const int DEFAULT_FREE_SEATS_PER_ADDRESS = 4;

    /**
     * The declarations.
     *
     * @return list<SettingDeclaration>
     */
    public static function declarations(): array
    {
        return [
            new SettingDeclaration(self::SEAT_HOLD_SECONDS, SettingType::Integer, self::DEFAULT_SEAT_HOLD_SECONDS),
            new SettingDeclaration(self::FREE_SEATS_PER_ADDRESS, SettingType::Integer, self::DEFAULT_FREE_SEATS_PER_ADDRESS),
            new SettingDeclaration(self::SEATS_HELD_PER_ADDRESS, SettingType::Integer, self::DEFAULT_SEATS_HELD_PER_ADDRESS),
            new SettingDeclaration(self::HOLDS_LAPSED_PER_ADDRESS, SettingType::Integer, self::DEFAULT_HOLDS_LAPSED_PER_ADDRESS),
            new SettingDeclaration(self::WAITLIST_OFFER_SECONDS, SettingType::Integer, 86_400),
            new SettingDeclaration(self::WAITLIST_TOGETHER_SECONDS, SettingType::Integer, 86_400),
            new SettingDeclaration(self::WAITLIST_REMINDER_SECONDS, SettingType::Integer, 7_200),
            new SettingDeclaration(self::WAITLIST_ENTRIES_PER_ADDRESS, SettingType::Integer, 2),
            new SettingDeclaration(self::ATTENDANCE_DUE_DAYS, SettingType::Integer, self::DEFAULT_ATTENDANCE_DUE_DAYS),
            new SettingDeclaration(self::WALK_IN_CODE_SECONDS, SettingType::Integer, self::DEFAULT_WALK_IN_CODE_SECONDS),
            new SettingDeclaration(self::SIGNATURE_REQUEST_CODE_SECONDS, SettingType::Integer, self::DEFAULT_SIGNATURE_REQUEST_CODE_SECONDS),
            new SettingDeclaration(self::SIGNATURE_REQUEST_EMAILS_PER_PERSON, SettingType::Integer, 3),
            new SettingDeclaration(self::SIGNATURE_REQUEST_EMAILS_PER_EVENT_PER_HOUR, SettingType::Integer, 30),
            new SettingDeclaration(self::SIGNATURE_REQUEST_EMAILS_PER_MAKER_PER_HOUR, SettingType::Integer, 30),
            new SettingDeclaration(self::SIGN_REMINDERS_ENABLED, SettingType::Boolean, self::DEFAULT_SIGN_REMINDERS_ENABLED),
            new SettingDeclaration(self::SIGN_REMINDER_SECONDS, SettingType::Integer, self::DEFAULT_SIGN_REMINDER_SECONDS),
            new SettingDeclaration(self::MESSAGE_DAYS_AFTER_END, SettingType::Integer, self::DEFAULT_MESSAGE_DAYS_AFTER_END),
            new SettingDeclaration(self::MESSAGES_PER_EVENT_PER_HOUR, SettingType::Integer, 20),
            new SettingDeclaration(self::PREREQUISITE_WINDOW_HOURS, SettingType::Integer, self::DEFAULT_PREREQUISITE_WINDOW_HOURS),
        ];
    }

    /**
     * What is wrong with a value of the days after which attendance is due, or null: a whole number of
     * at least 1, below the days after which instructors reach a class no more as stored now, for the
     * reason {@see SessionSettings::instructorDaysProblem()} gives.
     *
     * @param  string|int|bool|array<array-key, mixed>  $value  The value.
     * @param  \Closure(): int  $instructorDays  The days after which instructors reach a class no more, as stored now, read when the value is checked.
     */
    public static function attendanceDueDaysProblem(string|int|bool|array $value, \Closure $instructorDays): ?string
    {
        if (! is_int($value) || $value < 1) {
            return 'This setting is a whole number of at least 1.';
        }

        return $value < $instructorDays() ? null : 'The days after which attendance is due are fewer than the days after a class that its instructors can take attendance, '.SessionSettings::INSTRUCTOR_DAYS_AFTER_END.', which is '.$instructorDays().'.';
    }
}
