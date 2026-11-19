<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\NoShowAppealStatus;
use App\ApiClient\RegistrationNoShow;

/**
 * An appeal of a no-show as a person reads it (docs/design.md EVT-22): whether Appeal is offered, the
 * words that take its place once an appeal is on file, the day a class ended, and the last day to appeal,
 * each in the organization's time zone where it is a moment. A status this frontend's client does not
 * know, and a withdrawn appeal, whose no-show stopped counting otherwise, read as nothing here.
 */
final class NoShowAppealWords
{
    /** How a day is shown: the weekday, the month and the day, as the server writes one. */
    private const string DAY_SHOWN = 'l, F j';

    /** @var array<string, string> What the line says once an appeal is on file, by its status. */
    private const array STATUSES = [
        'pending' => 'Appeal sent',
        'granted' => 'Appeal granted',
        'declined' => 'Appeal declined',
    ];

    /**
     * Whether Appeal is offered: the no-show is not excused, no appeal of it is on file, and its last day
     * to appeal has not passed.
     *
     * @param  ?RegistrationNoShow  $noShow  The registration's no-show; null where it is none.
     * @param  \DateTimeImmutable  $now  Now.
     */
    public static function offered(?RegistrationNoShow $noShow, \DateTimeImmutable $now): bool
    {
        return $noShow !== null && $noShow->excusedAt === null && $noShow->appeal === null
            && $noShow->appealUntil !== null && $noShow->appealUntil > $now;
    }

    /**
     * What the line says in place of Appeal once an appeal is on file: "Appeal sent", "Appeal granted"
     * or "Appeal declined".
     *
     * @param  ?RegistrationNoShow  $noShow  The registration's no-show; null where it is none.
     * @return ?string Null where no appeal is on file, or it was withdrawn.
     */
    public static function status(?RegistrationNoShow $noShow): ?string
    {
        $status = $noShow?->appeal?->status;
        if ($status === null) {
            return null;
        }

        return self::STATUSES[$status instanceof NoShowAppealStatus ? $status->value : $status] ?? null;
    }

    /**
     * The last day to appeal, in words: the day before the moment appeals close, where the organization is.
     *
     * @param  \DateTimeImmutable  $until  The moment appeals close, the start of a day.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     */
    public static function lastDay(\DateTimeImmutable $until, \DateTimeZone $zone): string
    {
        return $until->modify('-1 second')->setTimezone($zone)->format(self::DAY_SHOWN);
    }

    /**
     * The day a class ended, in words: its last meeting's day.
     *
     * @param  CalendarEvent  $event  The class.
     * @return ?string Null where it has no meeting.
     */
    public static function classDay(CalendarEvent $event): ?string
    {
        $meetings = $event->meetings;
        $last = end($meetings);

        return $last instanceof CalendarMeeting ? self::day($last->day) : null;
    }

    /**
     * A day the API gives (year-month-day) in words: `Friday, December 18`.
     *
     * @param  string  $day  The day.
     * @return string The day in words; the text as given where it is not a day.
     */
    public static function day(string $day): string
    {
        $read = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $read === false || $read->format('Y-m-d') !== $day ? $day : $read->format(self::DAY_SHOWN);
    }
}
