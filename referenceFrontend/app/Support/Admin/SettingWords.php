<?php

declare(strict_types=1);

namespace App\Support\Admin;

use App\ApiClient\Organization;
use App\ApiClient\SettingGroup;

/**
 * A setting's name in words, and the line under it where it has one (docs/design.md OPS-16). The API
 * gives a setting no name of its own, so its name is read from its key: `backupKeepCount` reads "Backup
 * keep count", and `plugins.mail.key` "Plugins mail key". A key whose words would not say what the
 * setting does is named here instead, and a setting that needs a word of when to change it has its line.
 * A text setting of several lines is named here too, and its page draws it a field of several lines; one
 * written in Markdown, as a program's description is, is drawn in the documents' editor. A setting that
 * names the transport a channel is sent by has a line that says which plugin sends it. The group a setting
 * is listed under is the admin menu's group its part names.
 */
final class SettingWords
{
    /** @var array<string, string> The settings named in words of their own, by key. */
    private const array NAMES = [
        'automaticSwitchEnabled' => 'Switch ready memberships automatically',
        'demandCountsExpiring' => 'Count expiring certifications as class demand',
        'reviewInstructorMinimum' => 'Reviews a program needs before its instructors see them',
        'reviewOpenDays' => 'Days a review stays open',
        'reviewsAsked' => 'Ask attendees for a review',
        'sessionAttendanceDueDays' => 'Days after a session that its attendance is due',
        'sessionCancelHoursBefore' => 'Cancel for a full refund',
        'sessionCancellationFeePercent' => 'Cancellation fee after deadline',
        'sessionEarlyCheckInMinutes' => 'Minutes before the session that check-in opens',
        'sessionEarlyCheckInRefused' => 'Refuse check-ins before then',
        'sessionFewSeats' => 'Seats left at which a session says few seats left',
        'sessionHoldsLapsedPerAddress' => 'Holds one person\'s connection can let run out in one session in a day',
        'sessionInstructorDaysAfterEnd' => 'Days after a session that its instructors can still take attendance',
        'sessionKeepsMaterialsFee' => 'Refund materials fee',
        'sessionMessageDaysAfterEnd' => 'Days after a session that messages to its people can still be sent',
        'sessionMessagesPerSessionPerHour' => 'Messages one session\'s people can be sent in an hour, at most',
        'sessionPricingLevelChangeHoursBefore' => 'Switch pricing level',
        'sessionRecurrenceDaysAhead' => 'Days ahead to make the sessions of a repeat with no end',
        'sessionRegistrationClosesHoursBefore' => 'Registration closes',
        'sessionSeatHoldSeconds' => 'How long a seat is held while the person pays',
        'sessionSeatsHeldPerAddress' => 'Seats one person\'s connection can hold at once in one session',
        'sessionSignReminderSeconds' => 'How long before the session the reminder to sign is sent',
        'sessionSignRemindersEnabled' => 'Remind people of what they still have to sign',
        'sessionWaitlistEntriesPerAddress' => 'Places one person\'s connection can hold on a waiting list',
        'sessionWaitlistMode' => 'When a seat frees',
        'sessionWaitlistOfferSeconds' => 'How long an offer from the waiting list stays open',
        'sessionWaitlistReminderSeconds' => 'How long before an offer runs out its reminder is sent',
        'sessionWaitlistTogetherSeconds' => 'How long before registration closes a freed seat goes to everyone waiting at once',
        'sessionWaitlistWindowMinutes' => 'Minutes a freed seat is for the waiting list alone',
        'walkInCodeSeconds' => 'How long a walk-in code works',
        'feedbackButton' => 'Show the Feedback button',
        'firstTermStartsWithinDays' => 'First term starts within (days)',
        'gravatarEnabled' => 'Look up pictures from Gravatar',
        'legacyHardwarePlainHttpEnabled' => 'Let legacy hardware call over plain HTTP',
        'legacyHardwareServerAddress' => 'Server address for legacy hardware',
        'organizationAboutMembership' => 'About membership',
        'organizationAboutTeaching' => 'About teaching',
        'organizationReasonsToJoin' => 'Reasons to join',
        'prerequisiteRegisterWindowHours' => 'Hours a person has to book another class of a prerequisite they did not pass, before their later registration is canceled',
    ];

    /** @var array<string, string> The line under a setting's name, by key. */
    private const array HINTS = [
        'adminMessageSentAs' => 'admin, to start an admin\'s message under their own name, or organization, to start it as the general sender.',
        'automaticSwitchEnabled' => 'Each hour, every membership the old system bills that is ready is switched to billing here. Read on the production site alone.',
        'demandCountsExpiring' => 'Turn this on when more certifications expire.',
        'reviewInstructorMinimum' => 'At least 1. A program with fewer answered reviews shows its instructors no figures and no comments.',
        'reviewOpenDays' => '1 to 90. A review closes this many days after it is asked, and its link stops working.',
        'reviewQuestions' => 'The questions each review asks, in order, 10 at most. The key names the question in the reports: a small letter first, then letters and digits. A review keeps its questions as they were asked.',
        'reviewsAsked' => 'Set on the Session settings page.',
        'sessionCancelHoursBefore' => 'Set on the Session settings page.',
        'sessionCancellationFeePercent' => '100 keeps the whole price; 0 gives it all back even after the deadline.',
        'sessionEarlyCheckInMinutes' => 'A check-in or Start session earlier than this asks the instructor to confirm.',
        'sessionEarlyCheckInRefused' => 'Turn this on to refuse an early check-in or Start session instead of asking to confirm.',
        'sessionHoldsLapsedPerAddress' => 'After that many unpaid holds, that address waits until the next day.',
        'sessionInstructorDaysAfterEnd' => 'After this, an admin submits the attendance.',
        'sessionKeepsMaterialsFee' => 'Set on the Session settings page.',
        'sessionPricingLevelChangeHoursBefore' => 'Set on the Session settings page.',
        'sessionRecurrenceDaysAhead' => '30 to 366.',
        'sessionRegistrationClosesHoursBefore' => 'Set on the Session settings page.',
        'sessionSeatHoldSeconds' => 'The seats go back to everyone when the time runs out unpaid.',
        'sessionSeatsHeldPerAddress' => 'Counted by IP address, so one script cannot take every seat. A hold ends when it is paid or its time runs out.',
        'sessionSignRemindersEnabled' => 'A person registered by someone else is sent their own link, and everyone is reminded before the session.',
        'sessionWaitlistEntriesPerAddress' => 'Counted by IP address.',
        'sessionWaitlistMode' => 'Set on the Session settings page.',
        'sessionWaitlistTogetherSeconds' => 'With less time than this left, the seat is not offered in turn, since the offers could not run their course.',
        'sessionWaitlistWindowMinutes' => 'Applies where everyone on the list is messaged; 0 opens the seat to everyone at once.',
        'firstTermStartsWithinDays' => '0 to 365, 0 for no limit. On a plan that names a program, a new member\'s membership starts this many days after they join if they have not completed the program by then. With no limit, it starts only when they complete it.',
        'gravatarEnabled' => 'For people who gave no photo. Only a hash of the email address is sent.',
        'legacyHardwarePlainHttpEnabled' => 'Not secure: for hardware that cannot speak HTTPS, until it is replaced. It can be turned on once a legacy reader is added, and turns itself off when the key of the last one is revoked or the last one is deleted.',
        'legacyHardwareServerAddress' => 'Where legacy hardware reaches this server over plain HTTP, such as http://192.0.2.5:8193. It is sent to a legacy reader with its key.',
        'organizationAboutMembership' => 'Shown on the Become a member page, under How joining works.',
        'organizationAboutTeaching' => 'Shown on the Teaching page to a person who teaches nothing.',
        'organizationReasonsToJoin' => 'Shown on the Become a member page under What membership includes, and to a person who is not signed in and opens something for members.',
    ];

    /** @var array<string, array{0: string, 1: string}> The settings that name the transport a channel is sent by, by key: what is said while a plugin sends it, the plugin's name after it, and what is said while none does. */
    private const array TRANSPORTS = [
        'notificationEmailTransport' => ['Email is sent by', 'No plugin that is on sends email. No email is sent until one is.'],
        'notificationTextTransport' => ['Texts are sent by', 'No plugin that is on sends texts. No text is sent until one is.'],
    ];

    /** @var list<string> The text settings of several lines, by key. */
    private const array SEVERAL_LINES = [
        'organizationAboutMembership',
        'organizationAboutTeaching',
        'organizationPostalAddress',
        'organizationReasonsToJoin',
    ];

    /** @var list<string> The text settings written in Markdown, as a program's description is, by key. */
    private const array MARKDOWN = [
        'organizationAboutMembership',
        'organizationAboutTeaching',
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
     * The group of the admin menu a setting is listed under, as the API names its group: More for a group
     * this frontend does not know, which a newer server may send.
     *
     * @param  SettingGroup|string  $group  The setting's group, as the API answers it.
     */
    public static function menuGroup(SettingGroup|string $group): AdminMenuGroup
    {
        return match ($group) {
            SettingGroup::Access => AdminMenuGroup::Access,
            SettingGroup::Communications => AdminMenuGroup::Communications,
            SettingGroup::Financials => AdminMenuGroup::Money,
            SettingGroup::Programs => AdminMenuGroup::Programs,
            SettingGroup::Reports => AdminMenuGroup::ReportsAndRecords,
            SettingGroup::OpsSettings => AdminMenuGroup::SetUp,
            SettingGroup::SysSettings => AdminMenuGroup::System,
            default => AdminMenuGroup::More,
        };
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
     * The line that says which plugin sends a channel, for a setting that names the transport the channel is
     * sent by (docs/design.md NTF-6): the plugin's own name where one that is on sends it, else that nothing is
     * sent on it until one is. Null for any other setting.
     *
     * @param  string  $key  The setting's key.
     * @param  ?Organization  $organization  The organization as the API answers it, which names each channel's transport; null where it was not read.
     */
    public static function transport(string $key, ?Organization $organization): ?string
    {
        $words = self::TRANSPORTS[$key] ?? null;
        if ($words === null || $organization === null) {
            return null;
        }
        $name = $key === 'notificationEmailTransport' ? $organization->emailTransportName : $organization->textTransportName;

        return $name !== null ? "{$words[0]} {$name}." : $words[1];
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

    /**
     * Whether a text setting is written in Markdown, as a program's description is, and its page draws it in
     * the documents' editor.
     *
     * @param  string  $key  The setting's key.
     */
    public static function markdown(string $key): bool
    {
        return in_array($key, self::MARKDOWN, true);
    }
}
