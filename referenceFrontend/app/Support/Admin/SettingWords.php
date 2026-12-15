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
        'classDemandCountsExpiring' => 'Count expiring certifications as class demand',
        'classReviewInstructorMinimum' => 'Reviews a class needs before its instructors read them',
        'classReviewOpenDays' => 'Days a class review stays open',
        'classReviewsAsked' => 'Ask attendees for a review',
        'eventAttendanceDueDays' => 'Days after a class that its attendance is due',
        'eventCancelHoursBefore' => 'Hours before a class until which a cancel refunds everything',
        'eventCancellationFeePercent' => 'Cancellation fee after that deadline (%)',
        'eventEarlyCheckInMinutes' => 'Minutes before a class that check-in opens',
        'eventEarlyCheckInRefused' => 'Refuse check-ins before then',
        'eventFewSeats' => 'Seats left at which an event shows few seats',
        'eventHoldsLapsedPerAddress' => 'Holds one network address can let lapse at one event in a day',
        'eventInstructorDaysAfterEnd' => 'Days after a class that its instructors can take attendance',
        'eventMessageDaysAfterEnd' => 'Days after a class that messages about it can be written',
        'eventMessagesPerEventPerHour' => 'Messages about one class in an hour, at most',
        'eventPricingLevelChangeHoursBefore' => 'Hours before a class until which a person can switch pricing level',
        'eventRecurrenceDaysAhead' => 'Days ahead to make the events of a repeat with no end',
        'eventRegistrationClosesHoursBefore' => 'Hours before a class that registration closes',
        'eventSeatHoldSeconds' => 'Seconds a seat is held while it is paid for',
        'eventSeatsHeldPerAddress' => 'Seats one network address can hold at one event',
        'eventSignReminderSeconds' => 'Seconds before a class that the reminder to sign is sent',
        'eventSignRemindersEnabled' => 'Remind people of what they still have to sign',
        'eventWaitlistEntriesPerAddress' => 'Places one network address can hold on a waiting list',
        'eventWaitlistMode' => 'When a seat frees',
        'eventWaitlistOfferSeconds' => 'Seconds a seat offered from the waiting list is held',
        'eventWaitlistReminderSeconds' => 'Seconds before an offer runs out that its reminder is sent',
        'eventWaitlistTogetherSeconds' => 'Seconds before registration closes that a freed seat is offered to everyone waiting',
        'eventWaitlistWindowMinutes' => 'Minutes a freed seat is for the waiting list alone',
        'eventWalkInCodeSeconds' => 'Seconds a walk-in code works',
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
        'classDemandCountsExpiring' => 'Turn this on when more certifications expire.',
        'classReviewInstructorMinimum' => 'At least 1. A class with fewer answered reviews shows its instructors no figures and no comments.',
        'classReviewOpenDays' => '1 to 90. A review closes this many days after it is asked, and its link stops working.',
        'classReviewQuestions' => 'The questions each review asks, in order, 10 at most. The key names the question in the reports: a small letter first, then letters and digits. A review keeps its questions as they were asked.',
        'classReviewsAsked' => 'Set on the Event settings page.',
        'eventCancelHoursBefore' => 'Set on the Event settings page.',
        'eventCancellationFeePercent' => 'Set on the Event settings page.',
        'eventEarlyCheckInMinutes' => 'A check-in or Start class earlier than this asks the instructor to confirm.',
        'eventEarlyCheckInRefused' => 'Turn this on to refuse an early check-in or Start class instead of asking to confirm.',
        'eventInstructorDaysAfterEnd' => 'After this, an admin submits the attendance.',
        'eventPricingLevelChangeHoursBefore' => 'Set on the Event settings page; -1 allows no switching.',
        'eventRecurrenceDaysAhead' => '30 to 366.',
        'eventRegistrationClosesHoursBefore' => 'Set on the Event settings page.',
        'eventSignRemindersEnabled' => 'A person registered by someone else is sent their own link, and everyone is reminded before the class.',
        'eventWaitlistMode' => 'Set on the Event settings page.',
        'eventWaitlistWindowMinutes' => 'Where everyone waiting is told. 0 for none.',
        'firstTermStartsWithinDays' => '0 to 365, 0 for no limit. On a plan that names a course, a new member\'s membership starts this many days after they join if they have not completed the course by then. With no limit, it starts only when they complete it.',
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
