<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\CalendarEvent;
use App\ApiClient\EventSeatsStanding;
use App\ApiClient\EventType;
use App\ApiClient\WaitlistEntry;
use App\ApiClient\WaitlistEntryState;

/**
 * The words of an event's waiting list (docs/design.md EVT-6, EVT-31), for the event's panel, the person's
 * page of registrations and the admins' page of the event. It says what the server answered and decides
 * nothing: a place in line is the server's `position`, an offer and its time are the place's own, and
 * whether the event is full is how its seats stand.
 */
final class WaitlistWords
{
    /** The button that joins the waiting list. */
    public const string JOIN = 'Join the waiting list';

    /** The button that leaves it, which declines a seat offered. */
    public const string LEAVE = 'Leave the waiting list';

    /** The button that takes the seat offered. */
    public const string TAKE = 'Take the seat';

    /** What a person waiting reads where everyone waiting is told and a seat is open now. */
    public const string OPEN = 'A seat is open. The first to sign up has it.';

    /** What a person reads once they joined, a visitor on the side, since the server gives a visitor no place in line. */
    public const string JOINED = 'You are on the waiting list.';

    /** The field of the join form that names the pricing level whose list is joined. */
    public const string LEVEL_FIELD = 'pricingLevelId';

    /** What a person reads once they left it. */
    public const string LEFT = 'You left the waiting list.';

    /** How a time of day is written. */
    private const string TIME = 'g:i a';

    /**
     * That the event is full, for a full event: "This class is full." or "This event is full."; null where
     * its seats do not stand full.
     *
     * @param  CalendarEvent  $event  The event, as readEvent answered it.
     */
    public static function full(CalendarEvent $event): ?string
    {
        if ($event->seats?->standing !== EventSeatsStanding::Full) {
            return null;
        }

        return $event->type === EventType::ClassValue ? 'This class is full.' : 'This event is full.';
    }

    /**
     * The button that joins one pricing level's waiting list: "Join the waiting list for VIP".
     *
     * @param  string  $level  The level's name.
     */
    public static function joinLevel(string $level): string
    {
        return self::JOIN.' for '.$level;
    }

    /**
     * Whether the place still stands in line: waiting, or with a seat offered.
     *
     * @param  ?WaitlistEntry  $entry  The place; null for none.
     */
    public static function standing(?WaitlistEntry $entry): bool
    {
        return $entry !== null && in_array($entry->state, [WaitlistEntryState::Waiting, WaitlistEntryState::Offered], true);
    }

    /**
     * Whether a seat is offered to the place now.
     *
     * @param  WaitlistEntry  $entry  The place.
     */
    public static function offered(WaitlistEntry $entry): bool
    {
        return $entry->state === WaitlistEntryState::Offered && $entry->offerExpiresAt !== null;
    }

    /**
     * What the place is to the person whose it is: "A seat is offered to you until 3:30 pm.", or "You
     * are 2nd on the waiting list.", or "You are on the waiting list." where the server gives no place;
     * a place in a pricing level's list names the level ("You are 2nd on the waiting list for VIP.").
     *
     * @param  WaitlistEntry  $entry  The place, waiting or offered.
     * @param  \DateTimeZone  $zone  The organization's time zone, in which the time is shown.
     * @param  \DateTimeImmutable  $now  Now, for whether the time is today.
     */
    public static function place(WaitlistEntry $entry, \DateTimeZone $zone, \DateTimeImmutable $now): string
    {
        $level = $entry->pricingLevel?->name;
        if (self::offered($entry) && $entry->offerExpiresAt !== null) {
            return 'A seat'.($level !== null ? ' at '.$level : '').' is offered to you until '.self::until($entry->offerExpiresAt, $zone, $now).'.';
        }
        $list = 'the waiting list'.($level !== null ? ' for '.$level : '');

        return $entry->position === null ? 'You are on '.$list.'.' : 'You are '.self::ordinal($entry->position).' on '.$list.'.';
    }

    /**
     * A moment as the waiting list says it: the time of day where it is today, else the day and the time.
     *
     * @param  \DateTimeImmutable  $moment  The moment.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @param  \DateTimeImmutable  $now  Now.
     */
    public static function until(\DateTimeImmutable $moment, \DateTimeZone $zone, \DateTimeImmutable $now): string
    {
        $local = $moment->setTimezone($zone);
        $today = $now->setTimezone($zone)->format('Y-m-d') === $local->format('Y-m-d');

        return $local->format($today ? self::TIME : 'l j F \a\t '.self::TIME);
    }

    /**
     * A place in line as a person reads it: 1st, 2nd, 3rd, 4th, 11th, 21st.
     *
     * @param  int  $position  The place, from 1.
     */
    public static function ordinal(int $position): string
    {
        $suffix = match (true) {
            in_array($position % 100, [11, 12, 13], true) => 'th',
            $position % 10 === 1 => 'st',
            $position % 10 === 2 => 'nd',
            $position % 10 === 3 => 'rd',
            default => 'th',
        };

        return $position.$suffix;
    }
}
