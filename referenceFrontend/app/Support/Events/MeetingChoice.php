<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\ApiClient\CalendarMeeting;

/**
 * Which meeting of an event a roster is taken at (docs/design.md POR-12, EVT-9): the one a page names,
 * or else the one on today, or else the next to end, or else the last. Every meeting is the server's;
 * nothing here is kept.
 */
final class MeetingChoice
{
    /**
     * The meeting a roster shows.
     *
     * @param  list<CalendarMeeting>  $meetings  The event's meetings, as the server answers them.
     * @param  ?string  $meetingId  The meeting the page names; null where it names none.
     * @param  \DateTimeImmutable  $now  Now.
     * @param  \DateTimeZone  $zone  The organization's time zone, in which a meeting's day is told.
     * @return ?CalendarMeeting Null where the event has no meeting, or none of the id named.
     */
    public static function chosen(array $meetings, ?string $meetingId, \DateTimeImmutable $now, \DateTimeZone $zone): ?CalendarMeeting
    {
        $ordered = self::ordered($meetings);
        if ($meetingId !== null) {
            foreach ($ordered as $meeting) {
                if ($meeting->id === $meetingId) {
                    return $meeting;
                }
            }

            return null;
        }

        return self::today($ordered, $now, $zone) ?? self::next($ordered, $now) ?? self::last($ordered);
    }

    /**
     * The first meeting on today, in the organization's time zone.
     *
     * @param  list<CalendarMeeting>  $meetings  The event's meetings.
     * @param  \DateTimeImmutable  $now  Now.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @return ?CalendarMeeting Null where none is on today.
     */
    public static function today(array $meetings, \DateTimeImmutable $now, \DateTimeZone $zone): ?CalendarMeeting
    {
        $today = $now->setTimezone($zone)->format('Y-m-d');
        foreach (self::ordered($meetings) as $meeting) {
            if ($meeting->startsAt->setTimezone($zone)->format('Y-m-d') === $today) {
                return $meeting;
            }
        }

        return null;
    }

    /**
     * The first meeting that has not ended.
     *
     * @param  list<CalendarMeeting>  $meetings  The event's meetings.
     * @param  \DateTimeImmutable  $now  Now.
     * @return ?CalendarMeeting Null where every one has ended.
     */
    public static function next(array $meetings, \DateTimeImmutable $now): ?CalendarMeeting
    {
        foreach (self::ordered($meetings) as $meeting) {
            if ($meeting->endsAt > $now) {
                return $meeting;
            }
        }

        return null;
    }

    /**
     * The last meeting.
     *
     * @param  list<CalendarMeeting>  $meetings  The event's meetings.
     * @return ?CalendarMeeting Null where there is none.
     */
    public static function last(array $meetings): ?CalendarMeeting
    {
        $ordered = self::ordered($meetings);

        return $ordered === [] ? null : $ordered[count($ordered) - 1];
    }

    /**
     * The meetings, the first first.
     *
     * @param  list<CalendarMeeting>  $meetings  The event's meetings.
     * @return list<CalendarMeeting>
     */
    public static function ordered(array $meetings): array
    {
        usort($meetings, static fn (CalendarMeeting $one, CalendarMeeting $other): int => $one->startsAt <=> $other->startsAt);

        return $meetings;
    }
}
