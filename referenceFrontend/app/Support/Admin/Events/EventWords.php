<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

use App\ApiClient\AgeLine;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\CalendarPlace;
use App\ApiClient\EventAudience;
use App\ApiClient\EventPlaceType;
use App\ApiClient\EventRange;
use App\ApiClient\EventRecurrence;
use App\ApiClient\EventRegistration;
use App\ApiClient\EventSeatsStanding;
use App\ApiClient\EventState;
use App\ApiClient\EventType;
use App\ApiClient\MeetingArea;
use App\ApiClient\Money;
use App\ApiClient\PricingLevel;
use App\ApiClient\RecurrenceFrequency;
use App\ApiClient\RepeatEventRequestRecurrence;
use App\ApiClient\WaitlistMode;
use App\ApiClient\WhoCanComeLine;
use App\Enums\Tone;
use App\Support\Admin\MoneyWords;
use App\Support\Admin\SeveralCallSave;
use App\Support\Admin\Words;

/**
 * The values the events operations answer, as the admins' event screens say them in plain words
 * (docs/design.md EVT-1, EVT-26, EVT-28, EVT-29): a state, an audience, how a person comes, a place,
 * a type, how seats stand, a recurrence, which events a cancel or a move reaches, and an age line. Each says what the API answered and
 * works nothing out. A value a newer server sends that this frontend's client does not know reads as
 * its text ({@see Words}).
 */
final class EventWords
{
    /**
     * Where an event stands, as a badge says it.
     *
     * @param  EventState|string  $state  The state the API answered.
     */
    public static function state(EventState|string $state): string
    {
        return match ($state) {
            EventState::Draft => 'Draft',
            EventState::Published => 'Published',
            EventState::Private => 'Private',
            EventState::Canceled => 'Canceled',
            default => Words::of($state),
        };
    }

    /**
     * The tone of a state's status.
     *
     * @param  EventState|string  $state  The state the API answered.
     */
    public static function stateTone(EventState|string $state): Tone
    {
        return match ($state) {
            EventState::Published => Tone::Success,
            EventState::Draft => Tone::Warning,
            EventState::Canceled => Tone::Danger,
            default => Tone::Neutral,
        };
    }

    /** The ways an event's waiting list gives out a seat that frees, by the value sent, as the event form offers them. */
    public const array WAITLIST_MODES = [
        'everyone' => 'Message everyone on the waiting list',
        'inTurn' => 'Offer it to the next in line',
    ];

    /**
     * The way an event's waiting list gives out a seat that frees, as the event form's choices say it.
     *
     * @param  WaitlistMode|string|null  $mode  The way the API answered; null where it answered none.
     */
    public static function waitlistMode(WaitlistMode|string|null $mode): string
    {
        $value = $mode instanceof WaitlistMode ? $mode->value : (string) $mode;

        return self::WAITLIST_MODES[$value] ?? Words::of($value);
    }

    /** What an admin's page says of who a private event is for. */
    public const string PRIVATE = 'Private: only admins see it';

    /**
     * Who an event is for.
     *
     * @param  EventAudience|string  $audience  The audience the API answered.
     */
    public static function audience(EventAudience|string $audience): string
    {
        return match ($audience) {
            EventAudience::Everyone => 'Everyone',
            EventAudience::Members => 'Members',
            default => Words::of($audience),
        };
    }

    /**
     * An event's registration, as the event form's choices say it.
     *
     * @param  EventRegistration|string  $registration  How the API says a person comes.
     */
    public static function registration(EventRegistration|string $registration): string
    {
        return match ($registration) {
            EventRegistration::Here => 'Required: people register here',
            EventRegistration::None => 'Not needed: just show up',
            default => Words::of($registration),
        };
    }

    /**
     * What type of event it is: a class of its course, or a general event, and a series where it has
     * more than one meeting. A course is the class's definition, so a series is never called a course.
     *
     * @param  CalendarEvent  $event  The event, as the API answered it.
     */
    public static function type(CalendarEvent $event): string
    {
        $type = match ($event->type) {
            EventType::ClassValue => $event->course === null ? 'A class' : 'A class of '.$event->course->name,
            EventType::GeneralEvent => 'A general event',
            null => 'An event',
            default => Words::of($event->type),
        };
        $meetings = count($event->meetings);

        return $meetings > 1 ? $type.', a series of '.$meetings.' meetings' : $type;
    }

    /**
     * Where an event is: the area's name, online, or the words of a place elsewhere.
     *
     * @param  ?CalendarPlace  $place  Its place, as the API answered it; null for none yet.
     */
    public static function place(?CalendarPlace $place): string
    {
        if ($place === null) {
            return 'No location yet';
        }

        return match ($place->type) {
            EventPlaceType::Area => $place->area->name ?? 'An area',
            EventPlaceType::Online => 'Online',
            EventPlaceType::Elsewhere => $place->words ?? 'Elsewhere',
            default => Words::of($place->type),
        };
    }

    /**
     * The areas a meeting is held in, in one line, in the order named (EVT-25): each area's name with the
     * times of its part where it names one, "Classroom 6:00–7:00 pm, then Wood shop 7:00–9:00 pm", and a
     * whole-meeting area with no times; empty for a meeting that names none.
     *
     * @param  CalendarMeeting  $meeting  The meeting, as the event's whole answer gave it.
     * @param  \DateTimeZone  $zone  The organization's zone.
     */
    public static function meetingAreas(CalendarMeeting $meeting, \DateTimeZone $zone): string
    {
        return self::areas($meeting->areas ?? [], $zone);
    }

    /**
     * Some areas of a meeting, in one line, as {@see meetingAreas()} says them.
     *
     * @param  list<MeetingArea>  $areas  The areas, in the order named.
     * @param  \DateTimeZone  $zone  The organization's zone.
     */
    public static function areas(array $areas, \DateTimeZone $zone): string
    {
        $parts = [];
        foreach ($areas as $area) {
            $parts[] = $area->startsAt === null || $area->endsAt === null
                ? $area->area->name
                : $area->area->name.' '.self::span($area->startsAt->setTimezone($zone), $area->endsAt->setTimezone($zone));
        }

        return implode(', then ', $parts);
    }

    /**
     * Whether an event's areas are worth a line for each meeting: a meeting names more than one, or one for
     * a part of it (EVT-25).
     *
     * @param  list<CalendarMeeting>  $meetings  The event's meetings.
     */
    public static function areasByMeeting(array $meetings): bool
    {
        foreach ($meetings as $meeting) {
            $areas = $meeting->areas ?? [];
            if (count($areas) > 1 || ($areas !== [] && $areas[0]->startsAt !== null)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A span of time on one day, "6:00–7:00 pm", or with each end's own half of the day where they differ.
     *
     * @param  \DateTimeImmutable  $from  Its start, where the organization is.
     * @param  \DateTimeImmutable  $until  Its end, where the organization is.
     */
    private static function span(\DateTimeImmutable $from, \DateTimeImmutable $until): string
    {
        return $from->format('a') === $until->format('a')
            ? $from->format('g:i').'–'.$until->format('g:i a')
            : $from->format('g:i a').'–'.$until->format('g:i a');
    }

    /**
     * How the seats stand, with the number the API gives.
     *
     * @param  CalendarEvent  $event  The event, as the API answered it.
     */
    public static function seats(CalendarEvent $event): string
    {
        $seats = $event->seats;
        if ($seats === null) {
            return 'Not known';
        }

        return match ($seats->standing) {
            EventSeatsStanding::NotNeeded => 'No seats: nobody registers here',
            EventSeatsStanding::NoLimit => 'No limit',
            EventSeatsStanding::Full => 'Full, of '.(int) $seats->limit,
            EventSeatsStanding::Few, EventSeatsStanding::Many => (int) $seats->left.' left of '.(int) $seats->limit,
            default => Words::of($seats->standing),
        };
    }

    /**
     * The lowest price of a course's or an event's pricing levels, as a record page's At a glance column
     * says it: the lowest nonmember's price, "$40.00", with "members free" where a member pays nothing,
     * "Free" where nobody pays, and null where no level that is not retired has a price.
     *
     * @param  list<PricingLevel>  $levels  The pricing levels, as the API answered them.
     */
    public static function lowestPrice(array $levels): ?string
    {
        $open = array_filter($levels, static fn (PricingLevel $level): bool => ! $level->retired);
        $nonmember = array_values(array_filter(array_map(static fn (PricingLevel $level): ?Money => $level->nonmemberPrice, $open)));
        $member = array_values(array_filter(array_map(static fn (PricingLevel $level): ?Money => $level->memberPrice, $open)));
        if ($nonmember === [] && $member === []) {
            return null;
        }
        $lowest = static function (array $prices): Money {
            $least = $prices[0];
            foreach ($prices as $price) {
                $least = $price->amount < $least->amount ? $price : $least;
            }

            return $least;
        };
        $membersFree = $member !== [] && MoneyWords::isNothing($lowest($member));
        $price = $nonmember !== [] ? $lowest($nonmember) : $lowest($member);
        if (MoneyWords::isNothing($price)) {
            return 'Free';
        }

        return MoneyWords::money($price).($membersFree ? ', members free' : '');
    }

    /**
     * A moment's day as a record page's At a glance column says it, where the organization is: "Sat 14 Feb",
     * with its year where it falls in another year than now, "Sat 14 Feb 2026".
     *
     * @param  \DateTimeInterface  $moment  The moment.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @param  \DateTimeInterface  $now  The moment it is seen from.
     */
    public static function glanceDay(\DateTimeInterface $moment, \DateTimeZone $zone, \DateTimeInterface $now): string
    {
        $day = \DateTimeImmutable::createFromInterface($moment)->setTimezone($zone);

        return $day->format($day->format('Y') === \DateTimeImmutable::createFromInterface($now)->setTimezone($zone)->format('Y') ? 'D j M' : 'D j M Y');
    }

    /**
     * A meeting's day and times, where the organization is, as the big line of an event's At a glance
     * column says it: "Sat 14 Feb, 10:00 am to 1:00 pm".
     *
     * @param  CalendarMeeting  $meeting  The meeting.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @param  \DateTimeInterface  $now  The moment it is seen from.
     */
    public static function meetingWhen(CalendarMeeting $meeting, \DateTimeZone $zone, \DateTimeInterface $now): string
    {
        $from = $meeting->startsAt->setTimezone($zone);
        $until = $meeting->endsAt->setTimezone($zone);
        $times = $from->format('a') === $until->format('a') ? $from->format('g:i').' to '.$until->format('g:i a') : $from->format('g:i a').' to '.$until->format('g:i a');

        return self::glanceDay($from, $zone, $now).', '.$times;
    }

    /** The weekdays as the calendar standard writes them, Monday first, with their names. */
    public const array WEEKDAYS = ['MO' => 'Monday', 'TU' => 'Tuesday', 'WE' => 'Wednesday', 'TH' => 'Thursday', 'FR' => 'Friday', 'SA' => 'Saturday', 'SU' => 'Sunday'];

    /** The weekdays of "Every weekday (Monday to Friday)", as the standard writes them. */
    public const array WORKDAYS = ['MO', 'TU', 'WE', 'TH', 'FR'];

    /** A weekday's place in its month as the standard numbers it, in words. */
    private const array PLACES = [1 => 'first', 2 => 'second', 3 => 'third', 4 => 'fourth', -1 => 'last'];

    /**
     * How often a recurrence repeats, the unit of "Repeat every", said with the number it follows.
     *
     * @param  RecurrenceFrequency  $frequency  How often.
     * @param  int  $interval  The number before it.
     */
    public static function unit(RecurrenceFrequency $frequency, int $interval): string
    {
        $one = match ($frequency) {
            RecurrenceFrequency::Daily => 'day',
            RecurrenceFrequency::Weekly => 'week',
            RecurrenceFrequency::Monthly => 'month',
            RecurrenceFrequency::Yearly => 'year',
        };

        return $interval === 1 ? $one : $one.'s';
    }

    /**
     * A numbered weekday as the standard writes it, such as `2TU` or `-1FR`, in words: "second
     * Tuesday", "last Friday". A code this frontend does not know reads as itself.
     *
     * @param  string  $code  The numbered weekday.
     */
    public static function numberedWeekday(string $code): string
    {
        if (preg_match('/^(-1|[1-4])(MO|TU|WE|TH|FR|SA|SU)$/', $code, $parts) !== 1) {
            return $code;
        }

        return self::PLACES[(int) $parts[1]].' '.self::WEEKDAYS[$parts[2]];
    }

    /**
     * How a recurrence repeats, as the usual calendars say it, without its end: "Daily", "Every 3 days",
     * "Weekly on Tuesday", "Every 2 weeks on Monday, Wednesday", "Every weekday (Monday to Friday)",
     * "Monthly on day 10", "Monthly on the second Tuesday", "Annually on November 24". A weekly rule that
     * names no weekday, and a yearly rule, take theirs from `$day`; without it they say how often alone.
     *
     * @param  EventRecurrence|RepeatEventRequestRecurrence  $rule  The recurrence, as answered or as the repeat form built it.
     * @param  ?\DateTimeInterface  $day  The day of an event of the run, where the organization is; null where none is known.
     */
    public static function repeats(EventRecurrence|RepeatEventRequestRecurrence $rule, ?\DateTimeInterface $day): string
    {
        $interval = is_int($rule->interval) ? $rule->interval : 1;
        $byDay = is_array($rule->byDay) ? $rule->byDay : [];
        $byMonthDay = is_array($rule->byMonthDay) ? $rule->byMonthDay : [];
        $frequency = $rule->frequency;
        if (is_string($frequency)) {
            $known = RecurrenceFrequency::tryFrom($frequency);
            if ($known === null) {
                return Words::of($frequency);
            }
            $frequency = $known;
        }
        $every = $interval === 1 ? null : 'Every '.$interval.' '.self::unit($frequency, $interval);
        if ($frequency === RecurrenceFrequency::Weekly && $every === null && $byDay === self::WORKDAYS) {
            return 'Every weekday (Monday to Friday)';
        }

        return match ($frequency) {
            RecurrenceFrequency::Daily => $every ?? 'Daily',
            RecurrenceFrequency::Weekly => ($every ?? 'Weekly').self::onWeekdays($byDay, $day),
            RecurrenceFrequency::Monthly => ($every ?? 'Monthly').match (true) {
                $byMonthDay !== [] => ' on day '.$byMonthDay[0],
                $byDay !== [] => ' on the '.self::numberedWeekday($byDay[0]),
                default => '',
            },
            RecurrenceFrequency::Yearly => ($every ?? 'Annually').($day === null ? '' : ' on '.$day->format('F j')),
        };
    }

    /**
     * A recurrence in words, as the event's page says it: how it repeats, then ", 13 times" for a count,
     * ", until December 31" for an end day (with its year where that is not the year of `$day`), or
     * nothing for one that never ends.
     *
     * @param  EventRecurrence|RepeatEventRequestRecurrence  $rule  The recurrence.
     * @param  ?\DateTimeInterface  $day  The day of an event of the run, where the organization is; null where none is known.
     */
    public static function recurrence(EventRecurrence|RepeatEventRequestRecurrence $rule, ?\DateTimeInterface $day): string
    {
        $until = is_string($rule->until) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $rule->until) : false;

        return self::repeats($rule, $day).match (true) {
            is_int($rule->count) => ', '.$rule->count.' times',
            $until instanceof \DateTimeImmutable => ', until '.$until->format($day !== null && $day->format('Y') === $until->format('Y') ? 'F j' : 'F j, Y'),
            is_string($rule->until) => ', until '.$rule->until,
            default => '',
        };
    }

    /**
     * When a recurrence ends, as the event forms say it under its rule: "Ends after 13 occurrences",
     * "Ends on December 31" (with its year where that is not the year of `$day`), or "Never ends".
     *
     * @param  EventRecurrence  $rule  The recurrence.
     * @param  ?\DateTimeInterface  $day  The day of an event of the run, where the organization is; null where none is known.
     */
    public static function ends(EventRecurrence $rule, ?\DateTimeInterface $day): string
    {
        $until = is_string($rule->until) ? \DateTimeImmutable::createFromFormat('!Y-m-d', $rule->until) : false;

        return match (true) {
            is_int($rule->count) => 'Ends after '.$rule->count.' '.($rule->count === 1 ? 'occurrence' : 'occurrences'),
            $until instanceof \DateTimeImmutable => 'Ends on '.$until->format($day !== null && $day->format('Y') === $until->format('Y') ? 'F j' : 'F j, Y'),
            is_string($rule->until) => 'Ends on '.$rule->until,
            default => 'Never ends',
        };
    }

    /**
     * One of the three choices of which events of a run a cancel or a move reaches, as a calendar names
     * it.
     *
     * @param  EventRange  $range  The choice.
     */
    public static function range(EventRange $range): string
    {
        return match ($range) {
            EventRange::ThisEvent => 'This event',
            EventRange::ThisAndFollowing => 'This and following events',
            EventRange::AllEvents => 'All events',
        };
    }

    /**
     * " on Monday, Wednesday" for a weekly rule's weekdays, Monday first, or the day's own weekday where
     * it names none.
     *
     * @param  list<string>  $byDay  The weekdays, `MO` to `SU`.
     * @param  ?\DateTimeInterface  $day  The day of an event of the run.
     */
    private static function onWeekdays(array $byDay, ?\DateTimeInterface $day): string
    {
        $names = [];
        foreach (self::WEEKDAYS as $code => $name) {
            if (in_array($code, $byDay, true)) {
                $names[] = $name;
            }
        }
        if ($names === [] && $day !== null) {
            $names[] = $day->format('l');
        }

        return $names === [] ? '' : ' on '.implode(', ', $names);
    }

    /**
     * Who of an age band may come, for one band.
     *
     * @param  WhoCanComeLine  $line  The band and its line.
     */
    public static function ageLine(WhoCanComeLine $line): string
    {
        $band = $line->untilAge === null ? 'From '.$line->fromAge : 'From '.$line->fromAge.' to '.($line->untilAge - 1);
        $rule = match ($line->line) {
            AgeLine::Alone => 'attends on their own',
            AgeLine::WithGuardian => 'attends with a guardian',
            AgeLine::NotAtAll => 'does not attend',
            default => Words::of($line->line),
        };

        return $band.': '.$rule;
    }

    /**
     * A day the API answers as `Y-m-d`, as a page shows a day. It is a day on the organization's
     * calendar already, so no zone is applied.
     *
     * @param  string  $day  The day.
     */
    public static function day(string $day): string
    {
        $read = \DateTimeImmutable::createFromFormat('!Y-m-d', $day);

        return $read === false ? $day : $read->format('l j F Y');
    }

    /** What an event's page says where the event has no picture. */
    public const string NO_PICTURE = 'No picture.';

    /** The tick on the event's form that removes its picture. */
    public const string REMOVE_PICTURE = 'Remove the picture';

    /** What the event's form says where a new picture was chosen and the tick that removes it was set. */
    public const string PICTURE_OR_REMOVE = 'Choose a new picture or remove the picture, not both.';

    /** What the event's form says beside the picture after a refusal of its other fields, since a file cannot be put back. */
    public const string PICTURE_AGAIN = 'Choose the picture again.';

    /** What a course's form says above its fields where the other changes were saved and the picture was refused. */
    public const string OTHERS_SAVED = SeveralCallSave::OTHERS_SAVED;

    /** What the event's form and page say in place of setting a picture, for a canceled event. */
    public const string CANCELED_PICTURE = 'You can\'t set the picture of a canceled event.';

    /**
     * What the new event's page says, in a notice that stays, where the event was made and its picture
     * was refused.
     *
     * @param  string  $words  The server's words for the refusal.
     */
    public static function pictureNotSaved(string $words): string
    {
        return 'The event was created. Its picture was not saved: '.rtrim($words).' Add it on its page.';
    }
}
