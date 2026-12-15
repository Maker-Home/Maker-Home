<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

/**
 * The cards of the Event settings page drawn from a list of settings (docs/design.md ADM-21), each with its
 * own Save: the card Waiting list default of the part Defaults, which every class and event follows unless
 * its own form sets otherwise, and the cards of the part Every class and event, settings no course or event
 * changes. A card names its settings in order, each with the unit an integer is drawn with, in words, or
 * null where it has none: a yes-or-no setting is drawn as a switch and a text setting with choices
 * ({@see CHOICES}) as those choices, as the setting's read declares its type. The cards Registration and
 * cancellation and Reviews are drawn by hand, since their fields are the forms' own.
 */
final class EventSettingCards
{
    /** The part of the page whose settings a course or an event follows unless it sets its own. */
    public const string DEFAULTS = 'defaults';

    /** The part of the page whose settings apply to every class and event. */
    public const string EVERY_EVENT = 'everyEvent';

    /**
     * The parts of the page a card's Save redraws: the cards of each part drawn from the list, held in a part
     * of their own under each heading, which the page draws with these ids.
     */
    public const string PARTS = 'eventSettingDefaultCards eventSettingEveryEventCards';

    /** The field under which a card carries each setting's value as it was drawn, by key. */
    public const string DRAWN = 'drawn';

    /** The field under which a card carries each setting's declared type, by key. */
    public const string TYPE = 'type';

    /**
     * Each card by its id, in the page's order: its part, its title, its settings with their units, and
     * `more`, where given, a setting set on its own page that the card links to.
     *
     * @var array<string, array{part: string, title: string, settings: array<string, ?string>, more?: string}>
     */
    public const array CARDS = [
        'waitlistDefault' => ['part' => self::DEFAULTS, 'title' => 'Waiting list default', 'settings' => ['eventWaitlistMode' => null]],
        'checkIn' => ['part' => self::EVERY_EVENT, 'title' => 'Check-in', 'settings' => ['eventEarlyCheckInMinutes' => 'minutes', 'eventEarlyCheckInRefused' => null]],
        'afterClass' => ['part' => self::EVERY_EVENT, 'title' => 'After a class', 'settings' => [
            'eventInstructorDaysAfterEnd' => 'days',
            'eventAttendanceDueDays' => 'days',
            'eventMessageDaysAfterEnd' => 'days',
            'eventMessagesPerEventPerHour' => 'messages',
        ]],
        'reviewWindows' => ['part' => self::EVERY_EVENT, 'title' => 'Review windows', 'settings' => ['classReviewOpenDays' => 'days', 'classReviewInstructorMinimum' => 'reviews'], 'more' => 'classReviewQuestions'],
        'registering' => ['part' => self::EVERY_EVENT, 'title' => 'Registering', 'settings' => [
            'eventSeatHoldSeconds' => 'seconds',
            'eventSeatsHeldPerAddress' => 'seats',
            'eventHoldsLapsedPerAddress' => 'holds',
            'eventWalkInCodeSeconds' => 'seconds',
            'eventSignRemindersEnabled' => null,
            'eventSignReminderSeconds' => 'seconds',
            'eventFewSeats' => 'seats',
            'prerequisiteRegisterWindowHours' => 'hours',
        ]],
        'waitlist' => ['part' => self::EVERY_EVENT, 'title' => 'Waiting list', 'settings' => [
            'eventWaitlistWindowMinutes' => 'minutes',
            'eventWaitlistOfferSeconds' => 'seconds',
            'eventWaitlistReminderSeconds' => 'seconds',
            'eventWaitlistTogetherSeconds' => 'seconds',
            'eventWaitlistEntriesPerAddress' => 'places',
        ]],
        'repeats' => ['part' => self::EVERY_EVENT, 'title' => 'Repeats', 'settings' => ['eventRecurrenceDaysAhead' => 'days']],
    ];

    /** @var array<string, array<string, string>> The choices of a text setting, each value by what it says, by key. */
    public const array CHOICES = ['eventWaitlistMode' => EventWords::WAITLIST_MODES];

    /** The words of the link to the page of a setting a card names under `more`. */
    public const string MORE = 'The questions asked are set on their own page.';

    /**
     * The ids of the cards of one part, in order.
     *
     * @param  string  $part  {@see DEFAULTS} or {@see EVERY_EVENT}.
     * @return list<string>
     */
    public static function of(string $part): array
    {
        return array_keys(array_filter(self::CARDS, static fn (array $card): bool => $card['part'] === $part));
    }

    /**
     * Every setting the cards draw, in the page's order.
     *
     * @return list<string>
     */
    public static function keys(): array
    {
        return array_merge(...array_values(array_map(static fn (array $card): array => array_keys($card['settings']), self::CARDS)));
    }

    /**
     * The card's form's name on its page, which a refusal of its Save names.
     *
     * @param  string  $card  The card's id.
     */
    public static function form(string $card): string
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
