<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

use App\Http\Controllers\Admin\Events\EventTermsDefaults;

/**
 * The cards of the Event settings page (docs/design.md ADM-21), in its two tabs: Defaults, which every course
 * and event follows unless its own page sets otherwise, and Every class and event, settings no course or
 * event changes. Each tab is one form with one Save. A card declares its tab, the subject it stands under, its
 * title and its settings in order, each with the unit an integer is drawn with, in words, or null where it has
 * none: a yes-or-no setting is drawn as a switch and a text setting with choices ({@see CHOICES}) as those
 * choices, as the setting's read declares its type. A card that names a `view` is drawn by that view, since
 * its fields are the forms' own: Registration and cancellation and Reviews.
 */
final class EventSettingCards
{
    /** The tab whose settings a course or an event follows unless it sets its own. */
    public const string DEFAULTS = 'defaults';

    /** The tab whose settings apply to every class and event. */
    public const string EVERY_EVENT = 'everyEvent';

    /** @var array<string, string> The route of each tab's page, by tab. */
    public const array ROUTES = [self::DEFAULTS => 'admin.eventSettings.index', self::EVERY_EVENT => 'admin.eventSettings.everyEvent'];

    /** The card drawn by hand whose settings are the terms' table. */
    public const string TERMS = 'terms';

    /** The card drawn by hand whose setting is whether a course's classes ask for a review. */
    public const string REVIEWS = 'reviews';

    /** The field under which a tab carries each setting's value as it was drawn, by its field's name. */
    public const string DRAWN = 'drawn';

    /** The field under which a tab carries each setting's declared type, by key. */
    public const string TYPE = 'type';

    /**
     * Each card by its id, in the page's order: its tab, its subject, its title, its settings with their units,
     * `view`, where given, the view that draws it, and `more`, where given, a setting set on its own page that
     * the card links to.
     *
     * @var array<string, array{tab: string, subject: string, title: string, settings: array<string, ?string>, view?: string, more?: string}>
     */
    public const array CARDS = [
        self::TERMS => ['tab' => self::DEFAULTS, 'subject' => 'Registration', 'title' => 'Registration and cancellation', 'view' => 'admin.events.eventSettings.terms', 'settings' => [
            EventTermsDefaults::SETTINGS[TermsForm::CLOSES] => null,
            EventTermsDefaults::SETTINGS[TermsForm::CHANGE] => null,
            EventTermsDefaults::SETTINGS[TermsForm::CANCEL] => null,
            EventTermsDefaults::SETTINGS[TermsForm::FEE] => null,
        ]],
        'waitlistDefault' => ['tab' => self::DEFAULTS, 'subject' => 'Waiting list', 'title' => 'When a seat frees', 'settings' => ['eventWaitlistMode' => null]],
        self::REVIEWS => ['tab' => self::DEFAULTS, 'subject' => 'After a class', 'title' => 'Reviews', 'view' => 'admin.events.eventSettings.reviews', 'settings' => [EventTermsDefaults::REVIEWS => null]],
        'registering' => ['tab' => self::EVERY_EVENT, 'subject' => 'Registration', 'title' => 'Registering', 'settings' => [
            'eventSeatHoldSeconds' => 'seconds',
            'eventSeatsHeldPerAddress' => 'seats',
            'eventHoldsLapsedPerAddress' => 'holds',
            'eventWalkInCodeSeconds' => 'seconds',
            'eventSignRemindersEnabled' => null,
            'eventSignReminderSeconds' => 'seconds',
            'eventFewSeats' => 'seats',
            'prerequisiteRegisterWindowHours' => 'hours',
        ]],
        'waitlist' => ['tab' => self::EVERY_EVENT, 'subject' => 'Waiting list', 'title' => 'Timings', 'settings' => [
            'eventWaitlistWindowMinutes' => 'minutes',
            'eventWaitlistOfferSeconds' => 'seconds',
            'eventWaitlistReminderSeconds' => 'seconds',
            'eventWaitlistTogetherSeconds' => 'seconds',
            'eventWaitlistEntriesPerAddress' => 'places',
        ]],
        'checkIn' => ['tab' => self::EVERY_EVENT, 'subject' => 'Check-in', 'title' => 'Check-in', 'settings' => ['eventEarlyCheckInMinutes' => 'minutes', 'eventEarlyCheckInRefused' => null]],
        'afterClass' => ['tab' => self::EVERY_EVENT, 'subject' => 'After a class', 'title' => 'Attendance and messages', 'settings' => [
            'eventInstructorDaysAfterEnd' => 'days',
            'eventAttendanceDueDays' => 'days',
            'eventMessageDaysAfterEnd' => 'days',
            'eventMessagesPerEventPerHour' => 'messages',
        ]],
        'reviewWindows' => ['tab' => self::EVERY_EVENT, 'subject' => 'After a class', 'title' => 'Review windows', 'settings' => ['classReviewOpenDays' => 'days', 'classReviewInstructorMinimum' => 'reviews'], 'more' => 'classReviewQuestions'],
        'repeats' => ['tab' => self::EVERY_EVENT, 'subject' => 'Repeats', 'title' => 'Repeats', 'settings' => ['eventRecurrenceDaysAhead' => 'days']],
    ];

    /** @var array<string, array<string, string>> The choices of a text setting, each value by what it says, by key. */
    public const array CHOICES = ['eventWaitlistMode' => EventWords::WAITLIST_MODES];

    /** The words of the link to the page of a setting a card names under `more`. */
    public const string MORE = 'The questions asked are set on their own page.';

    /**
     * The ids of the cards of one tab under each subject, the subjects in the order their first card stands.
     *
     * @param  string  $tab  {@see DEFAULTS} or {@see EVERY_EVENT}.
     * @return array<string, list<string>>
     */
    public static function subjects(string $tab): array
    {
        $subjects = [];
        foreach (self::CARDS as $card => $declared) {
            if ($declared['tab'] === $tab) {
                $subjects[$declared['subject']][] = $card;
            }
        }

        return $subjects;
    }

    /**
     * The ids of the cards of one tab, in order.
     *
     * @param  string  $tab  {@see DEFAULTS} or {@see EVERY_EVENT}.
     * @return list<string>
     */
    public static function of(string $tab): array
    {
        return array_keys(array_filter(self::CARDS, static fn (array $card): bool => $card['tab'] === $tab));
    }

    /**
     * Every setting the cards of one tab draw, in the page's order.
     *
     * @param  string  $tab  {@see DEFAULTS} or {@see EVERY_EVENT}.
     * @return list<string>
     */
    public static function keys(string $tab): array
    {
        return array_merge(...array_map(static fn (string $card): array => array_keys(self::CARDS[$card]['settings']), self::of($tab)));
    }

    /**
     * The tab's form's name on its page, which a refusal of its Save names.
     *
     * @param  string  $tab  {@see DEFAULTS} or {@see EVERY_EVENT}.
     */
    public static function form(string $tab): string
    {
        return 'eventSettings'.ucfirst($tab);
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
