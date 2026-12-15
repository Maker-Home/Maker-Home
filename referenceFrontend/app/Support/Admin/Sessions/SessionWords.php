<?php

declare(strict_types=1);

namespace App\Support\Admin\Sessions;

use App\ApiClient\AgeLine;
use App\ApiClient\CalendarArea;
use App\ApiClient\Money;
use App\ApiClient\PricingLevel;
use App\ApiClient\ProgramAudience;
use App\ApiClient\ProgramType;
use App\ApiClient\RecurrenceFrequency;
use App\ApiClient\RepeatSessionRequestRecurrence;
use App\ApiClient\Session;
use App\ApiClient\SessionPlace;
use App\ApiClient\SessionPlaceType;
use App\ApiClient\SessionRange;
use App\ApiClient\SessionRecurrence;
use App\ApiClient\SessionRegistration;
use App\ApiClient\SessionSeatsStatus;
use App\ApiClient\SessionState;
use App\ApiClient\WaitlistMode;
use App\ApiClient\WhoCanCome;
use App\ApiClient\WhoCanComeLine;
use App\Enums\Tone;
use App\Http\Controllers\Public\Sessions\TermsWords;
use App\Support\Admin\MoneyWords;
use App\Support\Admin\SeveralCallSave;
use App\Support\Admin\Words;

/**
 * The values the sessions operations answer, as the admins' session screens say them in plain words
 * (docs/design.md EVT-1, EVT-26, EVT-28, EVT-29): a state, an audience, how a person comes, a place,
 * a type, how seats stand, a recurrence, which sessions a cancel or a move reaches, and an age line. Each says what the API answered and
 * works nothing out. A value a newer server sends that this frontend's client does not know reads as
 * its text ({@see Words}).
 */
final class SessionWords
{
    /**
     * Where a session stands, as a badge says it.
     *
     * @param  SessionState|string  $state  The state the API answered.
     */
    public static function state(SessionState|string $state): string
    {
        return match ($state) {
            SessionState::Draft => 'Draft',
            SessionState::Published => 'Published',
            SessionState::Private => 'Private',
            SessionState::Canceled => 'Canceled',
            default => Words::of($state),
        };
    }

    /**
     * The tone of a state's status.
     *
     * @param  SessionState|string  $state  The state the API answered.
     */
    public static function stateTone(SessionState|string $state): Tone
    {
        return match ($state) {
            SessionState::Published => Tone::Success,
            SessionState::Draft => Tone::Warning,
            SessionState::Canceled => Tone::Danger,
            default => Tone::Neutral,
        };
    }

    /** The ways a session's waiting list gives out a seat that frees, by the value sent, as the session form offers them. */
    public const array WAITLIST_MODES = [
        'everyone' => 'Message everyone on the waiting list',
        'inTurn' => 'Offer it to the next in line',
    ];

    /**
     * The way a session's waiting list gives out a seat that frees, as the session form's choices say it.
     *
     * @param  WaitlistMode|string|null  $mode  The way the API answered; null where it answered none.
     */
    public static function waitlistMode(WaitlistMode|string|null $mode): string
    {
        $value = $mode instanceof WaitlistMode ? $mode->value : (string) $mode;

        return self::WAITLIST_MODES[$value] ?? Words::of($value);
    }

    /** What an admin's page says of who a private session is for. */
    public const string PRIVATE = 'Private: only admins see it';

    /**
     * Who a session is for.
     *
     * @param  ProgramAudience|string  $audience  The audience the API answered.
     */
    public static function audience(ProgramAudience|string $audience): string
    {
        return match ($audience) {
            ProgramAudience::Everyone => 'Everyone',
            ProgramAudience::Members => 'Members',
            default => Words::of($audience),
        };
    }

    /**
     * Who can come in one line: who it is for, then each age band that does not come on its own, as "Everyone ·
     * under 16 with a guardian".
     *
     * @param  WhoCanCome  $whoCanCome  Who can come, as the API answered it.
     */
    public static function whoCanCome(WhoCanCome $whoCanCome): string
    {
        $parts = [self::audience($whoCanCome->audience)];
        foreach ($whoCanCome->ageLines as $line) {
            $rule = match ($line->line) {
                AgeLine::WithGuardian => 'with a guardian',
                AgeLine::NotAtAll => 'cannot come',
                default => null,
            };
            if ($rule === null) {
                continue;
            }
            $band = match (true) {
                $line->fromAge === 0 && $line->untilAge !== null => 'under '.$line->untilAge,
                $line->untilAge === null => $line->fromAge.' and over',
                default => $line->fromAge.' to '.($line->untilAge - 1),
            };
            $parts[] = $band.' '.$rule;
        }

        return implode(' · ', $parts);
    }

    /**
     * A session's registration, as the session form's choices say it.
     *
     * @param  SessionRegistration|string  $registration  How the API says a person comes.
     */
    public static function registration(SessionRegistration|string $registration): string
    {
        return match ($registration) {
            SessionRegistration::Here => 'Required: people register here',
            SessionRegistration::None => 'Not needed: just show up',
            default => Words::of($registration),
        };
    }

    /**
     * A program's terms in a line, as a session's page says them under Use the program's terms (EVT-7):
     * "closes at the start · full refund until a day before · 100% after".
     *
     * @param  int  $closes  The hours before the start at which registration closes.
     * @param  int  $cancel  The hours before the start until which a cancel gives back everything.
     * @param  int  $fee  The cancellation fee after that, in whole percent.
     */
    public static function termsLine(int $closes, int $cancel, int $fee): string
    {
        return 'closes '.lcfirst(TermsWords::hoursBefore($closes)).' · full refund until '.lcfirst(TermsWords::hoursBefore($cancel)).' · '.TermsWords::feeAfter($fee).' after';
    }

    /**
     * A session's type, its program's: Class or Event.
     *
     * @param  Session  $session  The session, as the API answered it.
     */
    public static function type(Session $session): string
    {
        return self::programType($session->type);
    }

    /**
     * A program's type as a word: Class or Event.
     *
     * @param  ProgramType|string|null  $type  The type, as the API answered it.
     */
    public static function programType(ProgramType|string|null $type): string
    {
        return match ($type) {
            ProgramType::ClassValue => 'Class',
            ProgramType::Event => 'Event',
            null => 'Session',
            default => Words::of($type),
        };
    }

    /**
     * What names a session wherever a title stood: its program's name with its day beside it.
     *
     * @param  Session  $session  The session, as the API answered it.
     * @param  \DateTimeZone  $zone  The organization's zone, where its day falls.
     */
    public static function title(Session $session, \DateTimeZone $zone): string
    {
        return $session->title.', '.$session->startsAt->setTimezone($zone)->format('D j M');
    }

    /**
     * Where a session is: the area's name, online, or the words of a place elsewhere.
     *
     * @param  ?SessionPlace  $place  Its place, as the API answered it; null for none yet.
     */
    public static function place(?SessionPlace $place): string
    {
        if ($place === null) {
            return 'No location yet';
        }

        return match ($place->type) {
            SessionPlaceType::Area => $place->area->name ?? 'An area',
            SessionPlaceType::Online => 'Online',
            SessionPlaceType::Elsewhere => $place->words ?? 'Elsewhere',
            default => Words::of($place->type),
        };
    }

    /**
     * The areas a session books, in one line, in the order named (EVT-25): each area's name with the times
     * of its part where it names one, "Classroom 6:00–7:00 pm, then Wood shop 7:00–9:00 pm", and an area
     * held for the whole session with no times; empty for a session that books none.
     *
     * @param  list<CalendarArea>  $areas  The areas, in the order named.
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
     * @param  Session  $session  The session, as the API answered it.
     */
    public static function seats(Session $session): string
    {
        $seats = $session->seats;
        if ($seats === null) {
            return 'Not known';
        }

        return match ($seats->status) {
            SessionSeatsStatus::NotNeeded => 'No seats: nobody registers here',
            SessionSeatsStatus::NoLimit => 'No limit',
            SessionSeatsStatus::Full => 'Full, of '.(int) $seats->limit,
            SessionSeatsStatus::Few, SessionSeatsStatus::Many => (int) $seats->left.' left of '.(int) $seats->limit,
            default => Words::of($seats->status),
        };
    }

    /**
     * The lowest price of a program's or a session's pricing levels, as a record page's At a glance column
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
     * A session's day and times, where the organization is, as the big line of its At a glance column says
     * it: "Sat 14 Feb, 10:00 am to 1:00 pm".
     *
     * @param  Session  $session  The session.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @param  \DateTimeInterface  $now  The moment it is seen from.
     */
    public static function when(Session $session, \DateTimeZone $zone, \DateTimeInterface $now): string
    {
        $from = $session->startsAt->setTimezone($zone);
        $until = $session->endsAt->setTimezone($zone);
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
     * @param  SessionRecurrence|RepeatSessionRequestRecurrence  $rule  The recurrence, as answered or as the repeat form built it.
     * @param  ?\DateTimeInterface  $day  The day of a session of the run, where the organization is; null where none is known.
     */
    public static function repeats(SessionRecurrence|RepeatSessionRequestRecurrence $rule, ?\DateTimeInterface $day): string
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
     * A recurrence in words, as the session's page says it: how it repeats, then ", 13 times" for a count,
     * ", until December 31" for an end day (with its year where that is not the year of `$day`), or
     * nothing for one that never ends.
     *
     * @param  SessionRecurrence|RepeatSessionRequestRecurrence  $rule  The recurrence.
     * @param  ?\DateTimeInterface  $day  The day of a session of the run, where the organization is; null where none is known.
     */
    public static function recurrence(SessionRecurrence|RepeatSessionRequestRecurrence $rule, ?\DateTimeInterface $day): string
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
     * When a recurrence ends, as the session forms say it under its rule: "Ends after 13 occurrences",
     * "Ends on December 31" (with its year where that is not the year of `$day`), or "Never ends".
     *
     * @param  SessionRecurrence  $rule  The recurrence.
     * @param  ?\DateTimeInterface  $day  The day of a session of the run, where the organization is; null where none is known.
     */
    public static function ends(SessionRecurrence $rule, ?\DateTimeInterface $day): string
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
     * One of the three choices of which sessions of a run a cancel or a move reaches, as a calendar names
     * it.
     *
     * @param  SessionRange  $range  The choice.
     */
    public static function range(SessionRange $range): string
    {
        return match ($range) {
            SessionRange::ThisSession => 'This session',
            SessionRange::ThisAndFollowing => 'This and following sessions',
            SessionRange::AllSessions => 'All sessions',
        };
    }

    /**
     * " on Monday, Wednesday" for a weekly rule's weekdays, Monday first, or the day's own weekday where
     * it names none.
     *
     * @param  list<string>  $byDay  The weekdays, `MO` to `SU`.
     * @param  ?\DateTimeInterface  $day  The day of a session of the run.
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

    /** What a program's page says where the program has no picture. */
    public const string NO_PICTURE = 'No picture.';

    /** The tick on a program's form that removes its picture. */
    public const string REMOVE_PICTURE = 'Remove the picture';

    /** What a program's form says where a new picture was chosen and the tick that removes it was set. */
    public const string PICTURE_OR_REMOVE = 'Choose a new picture or remove the picture, not both.';

    /** What a program's form says beside the picture after a refusal of its other fields, since a file cannot be put back. */
    public const string PICTURE_AGAIN = 'Choose the picture again.';

    /** What a form of several calls says above its fields where the other changes were saved and the picture was refused. */
    public const string OTHERS_SAVED = SeveralCallSave::OTHERS_SAVED;
}
