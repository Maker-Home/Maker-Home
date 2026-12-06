<?php

declare(strict_types=1);

namespace App\Support\Calendar;

use App\ApiClient\CalendarAsk;
use App\ApiClient\CalendarEvent as Answer;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\CalendarNamed;
use App\ApiClient\EventAskType;
use App\ApiClient\EventPicture;
use App\ApiClient\EventPlaceType;
use App\ApiClient\EventPriceFor;
use App\ApiClient\EventRegistration;
use App\ApiClient\EventSeatsStanding;
use App\ApiClient\EventType;
use App\ApiClient\Money;
use App\ApiClient\PricingLevel;
use App\Enums\CalendarSeats;
use App\Enums\CalendarTone;
use App\Support\Admin\MoneyAmount;

/**
 * A line of the calendar from an event as listEvents answers it (docs/design.md EVT-2, EVT-6, EVT-28,
 * EVT-29). Every fact is the server's: its type, how a person comes, how its seats stand and how many are
 * left, which price the caller pays (`priceFor`), what it asks, a move and a canceling. This chooses only
 * the words a screen puts on them, and works out nothing: no count, no price, no standing.
 *
 * - **The first mark:** "Drop-in" for an event nobody registers for; for one of several meetings its type
 *   and the count, "Class · 4 Wednesdays" where every meeting is on one weekday and "Class · 4 meetings"
 *   otherwise, the count alone for a general event; else its first category, or "Class".
 * - **More marks:** two more of its categories at most, then "Registration required" where a person must register, "Moved" and "Canceled".
 * - **What it asks:** its age marks alone, in the server's words ("Ages 16 and up"); the agreements,
 *   which nearly every event asks, and being for members are said on the event's page.
 * - **The price:** the one the caller pays, with the member's small under it for anyone else, "member
 *   price" under it for a member who pays something, and "Free" alone where it is zero.
 * - **The seats:** "No sign-up needed", nothing where there is no limit, the number left, or "Full".
 * - **The button:** "Register", as the main type of button, where the server's `yours` says the
 *   signed-in caller may register; "Details" otherwise, and always for a visitor.
 * - **Registered:** the line carries "You are registered" where `yours` names a registration of the
 *   caller's, whether it is confirmed or its payment is still going through.
 * - **For members:** an event for members that the server answers in its short form, to a caller outside
 *   its audience, is its title and its time under the one mark "For members", with "Canceled" after it where
 *   it is canceled, no place, no seats, no price and the button "Details", which opens its page.
 * - **The picture:** the event's own, as the API gives it, which the list draws small beside the line, at
 *   its public address for a visitor (App\Support\Kit\PictureAddress).
 */
final class CalendarLines
{
    /** What the one button of a line says where the caller may not register, or nobody is signed in. */
    public const string ACTION = 'Details';

    /** What the one button of a line says where the server says the caller may register. */
    public const string REGISTER = 'Register';

    /** The one mark of an event for members that the server answers in its short form. */
    public const string FOR_MEMBERS = 'For members';

    /** The mark of an event a person must register for. */
    public const string REGISTRATION_REQUIRED = 'Registration required';

    /** How many categories a line shows after its first mark. */
    public const int MORE_CATEGORIES = 2;

    /**
     * The line for one event, on the day of its first meeting in the span.
     *
     * @param  Answer  $event  The event, as listEvents answers it.
     * @param  string  $href  The event's own page.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @param  CalendarSpan  $span  The days listed.
     * @param  ?EventPicture  $picture  Its picture as the API gives it; null for none.
     * @param  bool  $publicPicture  Whether the picture is drawn at its public address, for a visitor.
     * @return ?CalendarEvent Null for an event with no meeting, which the server never lists.
     */
    public static function line(Answer $event, string $href, \DateTimeZone $zone, CalendarSpan $span, ?EventPicture $picture = null, bool $publicPicture = false): ?CalendarEvent
    {
        $meeting = self::shownMeeting($event->meetings, $span);
        if ($meeting === null) {
            return null;
        }
        $days = array_values(array_unique(array_map(static fn (CalendarMeeting $each): string => $each->day, $event->meetings)));
        if (! $event->whole) {
            return new CalendarEvent($href, self::FOR_MEMBERS, CalendarTone::Plain, $event->title, $meeting->startsAt->setTimezone($zone), $meeting->endsAt->setTimezone($zone), '', null, CalendarSeats::NoSignUp, null, null, self::ACTION, false,
                marks: $event->cancellation === null ? [] : [new CalendarMark('Canceled', CalendarTone::Stopped)], days: $days);
        }
        [$type, $tone, $usedCategory] = self::firstMark($event, $zone);
        $member = $event->priceFor === EventPriceFor::Member;
        [$seatsWords, $seats] = self::seats($event);
        $mayRegister = $event->yours !== null && $event->yours->mayRegister;

        return new CalendarEvent(
            $href,
            $type,
            $tone,
            $event->title,
            $meeting->startsAt->setTimezone($zone),
            $meeting->endsAt->setTimezone($zone),
            self::place($event),
            $seatsWords,
            $seats,
            self::price($event, $member),
            self::otherPrice($event, $member),
            $mayRegister ? self::REGISTER : self::ACTION,
            $mayRegister,
            $event->yours?->registration !== null,
            asks: array_values(array_map(static fn (CalendarAsk $ask): string => $ask->words, array_filter($event->asks ?? [], static fn (CalendarAsk $ask): bool => $ask->type === EventAskType::Age))),
            marks: self::marks($event, $usedCategory),
            days: $days,
            picture: $picture,
            publicPicture: $publicPicture,
        );
    }

    /**
     * The meeting a line stands for: the first that starts on a day of the span, or the first of all.
     *
     * @param  list<CalendarMeeting>  $meetings  The event's meetings.
     * @param  CalendarSpan  $span  The days listed.
     */
    private static function shownMeeting(array $meetings, CalendarSpan $span): ?CalendarMeeting
    {
        $sorted = $meetings;
        usort($sorted, static fn (CalendarMeeting $one, CalendarMeeting $other): int => $one->startsAt <=> $other->startsAt);
        foreach ($sorted as $meeting) {
            if ($meeting->day >= $span->fromDay() && $meeting->day <= $span->untilDay()) {
                return $meeting;
            }
        }

        return $sorted[0] ?? null;
    }

    /**
     * The first mark, its colour, and the category it names, if it names one.
     *
     * @param  Answer  $event  The event.
     * @param  \DateTimeZone  $zone  The organization's time zone, in which a meeting's weekday is read.
     * @return array{0: string, 1: CalendarTone, 2: ?CalendarNamed}
     */
    private static function firstMark(Answer $event, \DateTimeZone $zone): array
    {
        $class = $event->type === EventType::ClassValue;
        if ($event->registration === EventRegistration::None) {
            return ['Drop-in', CalendarTone::Open, null];
        }
        $count = count($event->meetings);
        if ($count > 1) {
            $weekdays = array_unique(array_map(static fn (CalendarMeeting $meeting): string => $meeting->startsAt->setTimezone($zone)->format('l'), $event->meetings));
            $words = $count.' '.(count($weekdays) === 1 ? reset($weekdays).'s' : 'meetings');

            return $class ? ['Class · '.$words, CalendarTone::Teaching, null] : [$words, CalendarTone::Plain, null];
        }
        $category = $event->categories[0] ?? null;
        if ($category !== null) {
            return [$category->name, $class ? CalendarTone::Teaching : CalendarTone::Plain, $category];
        }

        return ['Class', $class ? CalendarTone::Teaching : CalendarTone::Plain, null];
    }

    /**
     * The marks after the first: two more categories at most, then a move and a canceling.
     *
     * @param  Answer  $event  The event.
     * @param  ?CalendarNamed  $usedCategory  The category the first mark names, if any.
     * @return list<CalendarMark>
     */
    private static function marks(Answer $event, ?CalendarNamed $usedCategory): array
    {
        $others = array_values(array_filter($event->categories ?? [], static fn (CalendarNamed $category): bool => $category->id !== $usedCategory?->id));
        $marks = array_map(static fn (CalendarNamed $category): CalendarMark => new CalendarMark($category->name, CalendarTone::Plain), array_slice($others, 0, self::MORE_CATEGORIES));
        if ($event->registration !== EventRegistration::None) {
            $marks[] = new CalendarMark(self::REGISTRATION_REQUIRED, CalendarTone::Plain);
        }
        if ($event->move !== null) {
            $marks[] = new CalendarMark('Moved', CalendarTone::Lacking);
        }
        if ($event->cancellation !== null) {
            $marks[] = new CalendarMark('Canceled', CalendarTone::Stopped);
        }

        return $marks;
    }

    /**
     * Where it is, as plain words: the area's name, "Online", or the words of a place elsewhere.
     *
     * @param  Answer  $event  The event.
     * @return string Empty where the server names no place.
     */
    private static function place(Answer $event): string
    {
        return match ($event->place?->type) {
            EventPlaceType::Area => $event->place->area === null ? '' : $event->place->area->name,
            EventPlaceType::Online => 'Online',
            EventPlaceType::Elsewhere => $event->place->words ?? '',
            default => '',
        };
    }

    /**
     * How its seats stand, in words and as the dot's colour, from the server's own standing.
     *
     * @param  Answer  $event  The event.
     * @return array{0: ?string, 1: CalendarSeats}
     */
    private static function seats(Answer $event): array
    {
        if ($event->cancellation !== null) {
            return [null, CalendarSeats::NoSignUp];
        }
        $left = $event->seats->left ?? 0;
        $leftWords = $left === 1 ? '1 seat left' : $left.' seats left';

        return match ($event->seats?->standing) {
            EventSeatsStanding::NotNeeded => ['No sign-up needed', CalendarSeats::NoSignUp],
            EventSeatsStanding::Many => [$leftWords, CalendarSeats::Plenty],
            EventSeatsStanding::Few => [$leftWords, CalendarSeats::Few],
            EventSeatsStanding::Full => ['Full', CalendarSeats::Full],
            default => [null, CalendarSeats::Plenty],
        };
    }

    /**
     * The price the caller pays, as the server says which: "Free" where it is zero; where the event offers
     * several pricing levels, "From" the least the caller would pay.
     *
     * @param  Answer  $event  The event.
     * @param  bool  $member  Whether the server says the caller pays the member's price.
     * @return ?string Null where the price is not stated.
     */
    private static function price(Answer $event, bool $member): ?string
    {
        if ($event->severalPricingLevels === true) {
            // Several levels: the least the caller would pay, as "From" that amount (EVT-43).
            return $event->lowestPrice === null ? null : 'From '.self::amount($event->lowestPrice);
        }
        $level = self::level($event);
        $own = $member ? $level?->memberPrice : $level?->nonmemberPrice;

        return $own === null ? null : self::amount($own);
    }

    /**
     * The event's one pricing level, where it offers one; null where none is given.
     *
     * @param  Answer  $event  The event.
     */
    private static function level(Answer $event): ?PricingLevel
    {
        foreach ($event->pricingLevels ?? [] as $level) {
            if (! $level->retired) {
                return $level;
            }
        }

        return null;
    }

    /**
     * The line small under the price: "member price" for a member, once, under the amount they pay, and
     * none under "Free", which says all there is; for anyone else, the member's price,
     * "members $160.00" or "members free". None for an event nobody registers for, nor where both prices
     * are free, nor where the event offers several pricing levels.
     *
     * @param  Answer  $event  The event.
     * @param  bool  $member  Whether the server says the caller pays the member's price.
     */
    private static function otherPrice(Answer $event, bool $member): ?string
    {
        if ($event->registration !== EventRegistration::Here || $event->severalPricingLevels === true) {
            return null;
        }
        $level = self::level($event);
        if ($member) {
            $own = $level?->memberPrice;

            return $own === null || $own->amount === 0 ? null : 'member price';
        }
        $members = $level?->memberPrice;
        $own = $level?->nonmemberPrice;
        if ($members === null || $own === null || ($members->amount === 0 && $own->amount === 0)) {
            return null;
        }

        return $members->amount === 0 ? 'members free' : 'members '.self::amount($members);
    }

    /**
     * An amount as every page writes it (`$40.00`, `$12.50`), or "Free" for none.
     *
     * @param  Money  $money  The amount.
     */
    private static function amount(Money $money): string
    {
        return $money->amount === 0 ? 'Free' : MoneyAmount::shown($money->amount, $money->currency);
    }
}
