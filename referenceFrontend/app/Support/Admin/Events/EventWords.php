<?php

declare(strict_types=1);

namespace App\Support\Admin\Events;

use App\ApiClient\AgeLine;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarPlace;
use App\ApiClient\EventAudience;
use App\ApiClient\EventPlaceType;
use App\ApiClient\EventRegistration;
use App\ApiClient\EventRepeatPattern;
use App\ApiClient\EventSeatsStanding;
use App\ApiClient\EventState;
use App\ApiClient\EventType;
use App\ApiClient\WaitlistMode;
use App\ApiClient\WhoCanComeLine;
use App\Support\Admin\Words;

/**
 * The values the events operations answer, as the admins' event screens say them in plain words
 * (docs/design.md EVT-1, EVT-26, EVT-28, EVT-29): a state, an audience, how a person comes, a place,
 * a type, how seats stand, a pattern of repeats and an age line. Each says what the API answered and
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
     * The kit's colour for a state's badge.
     *
     * @param  EventState|string  $state  The state the API answered.
     */
    public static function stateBadge(EventState|string $state): string
    {
        return match ($state) {
            EventState::Published => 'bg-success-lt',
            EventState::Draft => 'bg-warning-lt',
            EventState::Canceled => 'bg-danger-lt',
            default => 'bg-secondary-lt',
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
            EventRegistration::Elsewhere => 'On another site: sign-up is elsewhere',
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
     * A pattern of repeats.
     *
     * @param  EventRepeatPattern  $pattern  The pattern.
     */
    public static function pattern(EventRepeatPattern $pattern): string
    {
        return match ($pattern) {
            EventRepeatPattern::EveryWeeks => 'Every so many weeks',
            EventRepeatPattern::MonthlySameWeekday => 'Each month on the same weekday',
            EventRepeatPattern::MonthlyLastWeekday => 'Each month on the last such weekday',
        };
    }

    /**
     * What a pattern of repeats does, in one sentence, with the weeks where it has them.
     *
     * @param  EventRepeatPattern  $pattern  The pattern.
     * @param  ?int  $weeks  The weeks between two repeats, for every so many weeks.
     */
    public static function patternDoes(EventRepeatPattern $pattern, ?int $weeks): string
    {
        return match ($pattern) {
            EventRepeatPattern::EveryWeeks => $weeks === 1 ? 'every week' : 'every '.(int) $weeks.' weeks',
            EventRepeatPattern::MonthlySameWeekday => 'each month on the same weekday of the month',
            EventRepeatPattern::MonthlyLastWeekday => 'each month on the last such weekday of the month',
        };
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

    /** What the event's form says above its fields where the other changes were saved and the picture was refused. */
    public const string OTHERS_SAVED = 'The other changes were saved.';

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
        return 'The event was created. Its picture was not saved: '.rtrim($words).' Add it with Edit.';
    }
}
