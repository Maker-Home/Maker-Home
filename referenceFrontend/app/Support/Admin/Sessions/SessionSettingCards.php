<?php

declare(strict_types=1);

namespace App\Support\Admin\Sessions;

use App\Http\Controllers\Admin\Sessions\SessionTermsDefaults;

/**
 * The cards of the Session settings page (docs/design.md ADM-21), in its two tabs: Defaults, which every program
 * and session follows unless its own page sets otherwise, and Every program and session, settings none changes
 * on its own page. Each tab is one form with one Save, its cards in order under the tab's line. A card declares
 * its tab, its title and its settings in order, each with the unit an integer is drawn with, in words, or null
 * where it has none; a setting the server keeps in seconds ({@see SECONDS}) is drawn as a time with a unit,
 * minutes, hours or days (`<x-time-before>`), and sent as seconds. A yes-or-no setting is drawn as a switch and
 * a text setting with choices ({@see CHOICES}) as those choices, as the setting's read declares its type. A card
 * that names a `view` is drawn by that view, since its fields are the forms' own: Registration and
 * cancellation and Reviews.
 */
final class SessionSettingCards
{
    /** The tab whose settings a program or a session follows unless it sets its own. */
    public const string DEFAULTS = 'defaults';

    /** The tab whose settings apply to every program and session. */
    public const string EVERY_SESSION = 'everySession';

    /** @var array<string, string> The route of each tab's page, by tab. */
    public const array ROUTES = [self::DEFAULTS => 'admin.sessionSettings.index', self::EVERY_SESSION => 'admin.sessionSettings.everySession'];

    /** The unit of a setting the server keeps in seconds, drawn as a time with a unit and sent as seconds. */
    public const string SECONDS = 'seconds';

    /** The card drawn by hand whose settings are the terms' table. */
    public const string TERMS = 'terms';

    /** The card drawn by hand whose setting is whether a program's classes ask for a review. */
    public const string REVIEWS = 'reviews';

    /** The field under which a tab carries each setting's value as it was drawn, by its field's name. */
    public const string DRAWN = 'drawn';

    /** The field under which a tab carries each setting's declared type, by key. */
    public const string TYPE = 'type';

    /**
     * Each card by its id, in the page's order: its tab, its title, its settings with their units,
     * `view`, where given, the view that draws it, and `more`, where given, a setting set on its own page that
     * the card links to.
     *
     * @var array<string, array{tab: string, title: string, settings: array<string, ?string>, view?: string, more?: string}>
     */
    public const array CARDS = [
        self::TERMS => ['tab' => self::DEFAULTS, 'title' => 'Registration and cancellation', 'view' => 'admin.sessions.sessionSettings.terms', 'settings' => [
            SessionTermsDefaults::SETTINGS[TermsForm::CLOSES] => null,
            SessionTermsDefaults::SETTINGS[TermsForm::CHANGE] => null,
            SessionTermsDefaults::SETTINGS[TermsForm::CANCEL] => null,
            SessionTermsDefaults::KEEPS_FEE => null,
            SessionTermsDefaults::SETTINGS[TermsForm::FEE] => null,
        ]],
        'waitlistDefault' => ['tab' => self::DEFAULTS, 'title' => 'When a seat frees', 'settings' => ['sessionWaitlistMode' => null]],
        self::REVIEWS => ['tab' => self::DEFAULTS, 'title' => 'Reviews', 'view' => 'admin.sessions.sessionSettings.reviews', 'settings' => [SessionTermsDefaults::REVIEWS => null]],
        'registering' => ['tab' => self::EVERY_SESSION, 'title' => 'Registering', 'settings' => [
            'sessionSeatHoldSeconds' => self::SECONDS,
            'sessionSeatsHeldPerAddress' => 'seats',
            'sessionHoldsLapsedPerAddress' => 'holds',
            'walkInCodeSeconds' => self::SECONDS,
            'sessionSignRemindersEnabled' => null,
            'sessionSignReminderSeconds' => self::SECONDS,
            'sessionFewSeats' => 'seats',
            'prerequisiteRegisterWindowHours' => 'hours',
        ]],
        'waitlist' => ['tab' => self::EVERY_SESSION, 'title' => 'Timings', 'settings' => [
            'sessionWaitlistWindowMinutes' => 'minutes',
            'sessionWaitlistOfferSeconds' => self::SECONDS,
            'sessionWaitlistReminderSeconds' => self::SECONDS,
            'sessionWaitlistTogetherSeconds' => self::SECONDS,
            'sessionWaitlistEntriesPerAddress' => 'places',
        ]],
        'checkIn' => ['tab' => self::EVERY_SESSION, 'title' => 'Check-in', 'settings' => ['sessionEarlyCheckInMinutes' => 'minutes', 'sessionEarlyCheckInRefused' => null]],
        'afterClass' => ['tab' => self::EVERY_SESSION, 'title' => 'Attendance and messages', 'settings' => [
            'sessionInstructorDaysAfterEnd' => 'days',
            'sessionAttendanceDueDays' => 'days',
            'sessionMessageDaysAfterEnd' => 'days',
            'sessionMessagesPerSessionPerHour' => 'messages',
        ]],
        'reviewWindows' => ['tab' => self::EVERY_SESSION, 'title' => 'Review windows', 'settings' => ['reviewOpenDays' => 'days', 'reviewInstructorMinimum' => 'reviews'], 'more' => 'reviewQuestions'],
        'repeats' => ['tab' => self::EVERY_SESSION, 'title' => 'Repeats', 'settings' => ['sessionRecurrenceDaysAhead' => 'days']],
    ];

    /** @var array<string, array<string, string>> The choices of a text setting, each value by what it says, by key. */
    public const array CHOICES = ['sessionWaitlistMode' => SessionWords::WAITLIST_MODES];

    /** The words of the link to the page of a setting a card names under `more`. */
    public const string MORE = 'The questions asked are set on their own page.';

    /**
     * The ids of the cards of one tab, in order.
     *
     * @param  string  $tab  {@see DEFAULTS} or {@see EVERY_SESSION}.
     * @return list<string>
     */
    public static function of(string $tab): array
    {
        return array_keys(array_filter(self::CARDS, static fn (array $card): bool => $card['tab'] === $tab));
    }

    /**
     * Every setting the cards of one tab draw, in the page's order.
     *
     * @param  string  $tab  {@see DEFAULTS} or {@see EVERY_SESSION}.
     * @return list<string>
     */
    public static function keys(string $tab): array
    {
        return array_merge(...array_map(static fn (string $card): array => array_keys(self::CARDS[$card]['settings']), self::of($tab)));
    }

    /**
     * The tab's form's name on its page, which a refusal of its Save names.
     *
     * @param  string  $tab  {@see DEFAULTS} or {@see EVERY_SESSION}.
     */
    public static function form(string $tab): string
    {
        return 'sessionSettings'.ucfirst($tab);
    }

    /**
     * The card's id on its page, which its title's and its fields' ids start with.
     *
     * @param  string  $card  The card's id in {@see CARDS}.
     */
    public static function id(string $card): string
    {
        return 'eventSetting'.ucfirst($card);
    }

    /**
     * A setting's value as a card draws it and carries it under {@see DRAWN}: a whole number in digits, a
     * yes-or-no as `1` or `0`, a text as it stands; empty for anything else.
     *
     * @param  string|int|float|bool|array<mixed>|\stdClass|null  $value  The value as readSetting answered it.
     */
    public static function drawn(string|int|float|bool|array|\stdClass|null $value): string
    {
        return match (true) {
            is_bool($value) => $value ? '1' : '0',
            is_int($value), is_string($value) => (string) $value,
            default => '',
        };
    }
}
