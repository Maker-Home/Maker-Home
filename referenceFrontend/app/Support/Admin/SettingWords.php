<?php

declare(strict_types=1);

namespace App\Support\Admin;

/**
 * A setting's name in words, and the line under it where it has one (docs/design.md OPS-16). The API
 * gives a setting no name of its own, so its name is read from its key: `backupKeepCount` reads "Backup
 * keep count", and `plugins.mail.key` "Plugins mail key". A key whose words would not say what the
 * setting does is named here instead, and a setting that needs a word of when to change it has its line.
 * A text setting of several lines is named here too, and its page draws it a field of several lines.
 */
final class SettingWords
{
    /** @var array<string, string> The settings named in words of their own, by key. */
    private const array NAMES = [
        'automaticSwitchEnabled' => 'Switch ready memberships automatically',
        'demandCountsExpiring' => 'Count expiring certifications as class demand',
        'reviewInstructorMinimum' => 'Reviews a class needs before its instructors read them',
        'reviewOpenDays' => 'Days a session review stays open',
        'reviewsAsked' => 'Ask attendees for a review',
        'sessionAttendanceDueDays' => 'Days after a class that its attendance is due',
        'sessionCancelHoursBefore' => 'Hours before a class until which a cancel refunds everything',
        'sessionCancellationFeePercent' => 'Cancellation fee after that deadline (%)',
        'sessionEarlyCheckInMinutes' => 'Minutes before a class that check-in opens',
        'sessionEarlyCheckInRefused' => 'Refuse check-ins before then',
        'sessionFewSeats' => 'Seats left at which a session shows few seats',
        'sessionHoldsLapsedPerAddress' => 'Holds one network address can let lapse at one session in a day',
        'sessionInstructorDaysAfterEnd' => 'Days after a class that its instructors can take attendance',
        'sessionKeepsMaterialsFee' => 'Refund materials fee',
        'sessionMessageDaysAfterEnd' => 'Days after a class that messages about it can be written',
        'sessionMessagesPerSessionPerHour' => 'Messages about one class in an hour, at most',
        'sessionPricingLevelChangeHoursBefore' => 'Hours before a class until which a person can switch pricing level',
        'sessionRecurrenceDaysAhead' => 'Days ahead to make the sessions of a repeat with no end',
        'sessionRegistrationClosesHoursBefore' => 'Hours before a class that registration closes',
        'sessionSeatHoldSeconds' => 'Seconds a seat is held while it is paid for',
        'sessionSeatsHeldPerAddress' => 'Seats one network address can hold at one session',
        'sessionSignReminderSeconds' => 'Seconds before a class that the reminder to sign is sent',
        'sessionSignRemindersEnabled' => 'Remind people of what they still have to sign',
        'sessionWaitlistEntriesPerAddress' => 'Places one network address can hold on a waiting list',
        'sessionWaitlistMode' => 'When a seat frees',
        'sessionWaitlistOfferSeconds' => 'Seconds a seat offered from the waiting list is held',
        'sessionWaitlistReminderSeconds' => 'Seconds before an offer runs out that its reminder is sent',
        'sessionWaitlistTogetherSeconds' => 'Seconds before registration closes that a freed seat is offered to everyone waiting',
        'sessionWaitlistWindowMinutes' => 'Minutes a freed seat is for the waiting list alone',
        'walkInCodeSeconds' => 'Seconds a walk-in code works',
        'feedbackButton' => 'Show the Feedback button',
        'firstTermStartsWithinDays' => 'First term starts within (days)',
        'gravatarEnabled' => 'Look up pictures from Gravatar',
        'legacyHardwarePlainHttpEnabled' => 'Let legacy hardware call over plain HTTP',
        'legacyHardwareServerAddress' => 'Server address for legacy hardware',
        'organizationAboutTeaching' => 'About teaching',
        'organizationReasonsToJoin' => 'Reasons to join',
        'prerequisiteRegisterWindowHours' => 'Hours to register for another class after a prerequisite is not passed',
    ];

    /** @var array<string, string> The line under a setting's name, by key. */
    private const array HINTS = [
        'adminMessageSentAs' => 'admin, to start an admin\'s message under their own name, or organization, to start it as the general sender.',
        'automaticSwitchEnabled' => 'Each hour, every membership the old system bills that is ready is switched to billing here. Read on the production site alone.',
        'demandCountsExpiring' => 'Turn this on when more certifications expire.',
        'reviewInstructorMinimum' => 'At least 1. A class with fewer answered reviews shows its instructors no figures and no comments.',
        'reviewOpenDays' => '1 to 90. A review closes this many days after it is asked, and its link stops working.',
        'reviewQuestions' => 'The questions each review asks, in order, 10 at most. The key names the question in the reports: a small letter first, then letters and digits. A review keeps its questions as they were asked.',
        'reviewsAsked' => 'Set on the Session settings page.',
        'sessionCancelHoursBefore' => 'Set on the Session settings page.',
        'sessionCancellationFeePercent' => 'Set on the Session settings page.',
        'sessionEarlyCheckInMinutes' => 'A check-in or Start class earlier than this asks the instructor to confirm.',
        'sessionEarlyCheckInRefused' => 'Turn this on to refuse an early check-in or Start class instead of asking to confirm.',
        'sessionInstructorDaysAfterEnd' => 'After this, an admin submits the attendance.',
        'sessionKeepsMaterialsFee' => 'Set on the Session settings page.',
        'sessionPricingLevelChangeHoursBefore' => 'Set on the Session settings page; -1 allows no switching.',
        'sessionRecurrenceDaysAhead' => '30 to 366.',
        'sessionRegistrationClosesHoursBefore' => 'Set on the Session settings page.',
        'sessionSignRemindersEnabled' => 'A person registered by someone else is sent their own link, and everyone is reminded before the class.',
        'sessionWaitlistMode' => 'Set on the Session settings page.',
        'sessionWaitlistWindowMinutes' => 'Where everyone waiting is told. 0 for none.',
        'firstTermStartsWithinDays' => '0 to 365, 0 for no limit. On a plan that names a program, a new member\'s membership starts this many days after they join if they have not completed the program by then. With no limit, it starts only when they complete it.',
        'gravatarEnabled' => 'For people who gave no photo. Only a hash of the email address is sent.',
        'legacyHardwarePlainHttpEnabled' => 'Not secure: for hardware that cannot speak HTTPS, until it is replaced. It can be turned on once a legacy reader is added, and turns itself off when the key of the last one is revoked or the last one is deleted.',
        'legacyHardwareServerAddress' => 'Where legacy hardware reaches this server over plain HTTP, such as http://192.0.2.1:8193. It is sent to a legacy reader with its key.',
        'organizationAboutTeaching' => 'Shown on the Classes page to a member who teaches nothing.',
        'organizationReasonsToJoin' => 'Shown to a person who is not signed in and opens something for members.',
    ];

    /** @var list<string> The text settings of several lines, by key. */
    private const array SEVERAL_LINES = [
        'organizationAboutTeaching',
        'organizationPostalAddress',
        'organizationReasonsToJoin',
    ];

    /**
     * The setting's name in words, its first letter capital.
     *
     * @param  string  $key  The setting's key.
     */
    public static function name(string $key): string
    {
        return self::NAMES[$key] ?? ucfirst(strtolower(implode(' ', array_map(static fn (string $part): string => Words::of($part), explode('.', $key)))));
    }

    /**
     * The line under the setting's name; null where it has none.
     *
     * @param  string  $key  The setting's key.
     */
    public static function hint(string $key): ?string
    {
        return self::HINTS[$key] ?? null;
    }

    /**
     * Whether a text setting holds several lines, and its page draws it a field of several lines.
     *
     * @param  string  $key  The setting's key.
     */
    public static function severalLines(string $key): bool
    {
        return in_array($key, self::SEVERAL_LINES, true);
    }
}
