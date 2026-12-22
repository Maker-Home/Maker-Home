<?php

declare(strict_types=1);

namespace App\Support\Calendar;

use App\ApiClient\Money;
use App\ApiClient\PricingLevel;
use App\ApiClient\ProgramPicture;
use App\ApiClient\ProgramType;
use App\ApiClient\Session as Answer;
use App\ApiClient\SessionAsk;
use App\ApiClient\SessionAskType;
use App\ApiClient\SessionNamed;
use App\ApiClient\SessionPlaceType;
use App\ApiClient\SessionPriceFor;
use App\ApiClient\SessionRegistration;
use App\ApiClient\SessionSeatsStatus;
use App\Enums\CalendarSeats;
use App\Enums\CalendarTone;
use App\Http\Controllers\Public\Sessions\SessionPanel;
use App\Support\Admin\MoneyAmount;

/**
 * A line of the calendar from a session as listSessions answers it (docs/design.md EVT-2, EVT-6, EVT-28,
 * EVT-29). Every fact is the server's: its type, how a person comes, how its seats stand and how many are
 * left, which price the caller pays (`priceFor`), what it asks, a move and a canceling. This chooses only
 * the words a screen puts on them, and works out nothing: no count, no price, no standing.
 *
 * - **The first mark:** "Drop-in" for a session nobody registers for; else its first category, or "Class".
 * - **More marks:** two more of its categories at most, then "Registration required" where a person must register, "Moved" and "Canceled".
 * - **What it asks:** its age marks alone, in the server's words ("Ages 16 and up"); the agreements,
 *   which nearly every session asks, and being for members are said on the session's page.
 * - **The price:** the one the caller pays, with the member's small under it for anyone else, "member
 *   price" under it for a member who pays something, and "Free" alone where it is zero.
 * - **The seats:** "No sign-up needed", nothing where there is no limit, the number left, or "Full".
 * - **The button:** "Register", as the main type of button, where the server's `yours` says the
 *   signed-in caller may register; "Details" otherwise, and always for a visitor.
 * - **Registered:** the line carries "You are registered" where `yours` names a registration of the
 *   caller's, whether it is confirmed or its payment is still going through.
 * - **For members:** a session for members is drawn whole to every caller. To a caller outside its audience
 *   ({@see SessionPanel::outside()}), the price is the member's, with "for members" under it, as its
 *   program's card says it.
 * - **The picture:** the session's own, as the API gives it, which the list draws small beside the line, at
 *   its public address for a visitor (App\Support\Kit\PictureUrl).
 */
final class CalendarLines
{
    /** What the one button of a line says where the caller may not register, or nobody is signed in. */
    public const string ACTION = 'Details';

    /** What the one button of a line says where the server says the caller may register. */
    public const string REGISTER = 'Register';

    /** The mark of a session a person must register for. */
    public const string REGISTRATION_REQUIRED = 'Registration required';

    /** How many categories a line shows after its first mark. */
    public const int MORE_CATEGORIES = 2;

    /**
     * The line for one session, on the day it starts.
     *
     * @param  Answer  $session  The session, as listSessions answers it.
     * @param  string  $href  The session's own page.
     * @param  \DateTimeZone  $zone  The organization's time zone.
     * @param  ?ProgramPicture  $picture  Its picture as the API gives it; null for none.
     * @param  bool  $publicPicture  Whether the picture is drawn at its public address, for a visitor.
     */
    public static function line(Answer $session, string $href, \DateTimeZone $zone, ?ProgramPicture $picture = null, bool $publicPicture = false): CalendarSession
    {
        [$type, $tone, $usedCategory] = self::firstMark($session);
        $outside = SessionPanel::outside($session);
        $member = $outside || $session->priceFor === SessionPriceFor::Member;
        [$seatsWords, $seats] = self::seats($session);
        $mayRegister = $session->yours !== null && $session->yours->mayRegister;

        return new CalendarSession(
            $href,
            $type,
            $tone,
            $session->title,
            $session->startsAt->setTimezone($zone),
            $session->endsAt->setTimezone($zone),
            self::place($session),
            $seatsWords,
            $seats,
            self::price($session, $member, $outside),
            $outside ? (self::price($session, true, true) === null ? null : SessionPanel::FOR_MEMBERS) : self::otherPrice($session, $member),
            $mayRegister ? self::REGISTER : self::ACTION,
            $mayRegister,
            $session->yours?->registration !== null,
            asks: array_values(array_map(static fn (SessionAsk $ask): string => $ask->words, array_filter($session->asks ?? [], static fn (SessionAsk $ask): bool => $ask->type === SessionAskType::Age))),
            marks: self::marks($session, $usedCategory),
            picture: $picture,
            publicPicture: $publicPicture,
        );
    }

    /**
     * The first mark, its colour, and the category it names, if it names one.
     *
     * @param  Answer  $session  The session.
     * @return array{0: string, 1: CalendarTone, 2: ?SessionNamed}
     */
    private static function firstMark(Answer $session): array
    {
        $class = $session->type === ProgramType::ClassValue;
        if ($session->registration === SessionRegistration::None) {
            return ['Drop-in', CalendarTone::Open, null];
        }
        $category = $session->categories[0] ?? null;
        if ($category !== null) {
            return [$category->name, $class ? CalendarTone::Teaching : CalendarTone::Plain, $category];
        }

        return ['Class', $class ? CalendarTone::Teaching : CalendarTone::Plain, null];
    }

    /**
     * The marks after the first: two more categories at most, then a move and a canceling.
     *
     * @param  Answer  $session  The session.
     * @param  ?SessionNamed  $usedCategory  The category the first mark names, if any.
     * @return list<CalendarMark>
     */
    private static function marks(Answer $session, ?SessionNamed $usedCategory): array
    {
        $others = array_values(array_filter($session->categories ?? [], static fn (SessionNamed $category): bool => $category->id !== $usedCategory?->id));
        $marks = array_map(static fn (SessionNamed $category): CalendarMark => new CalendarMark($category->name, CalendarTone::Plain), array_slice($others, 0, self::MORE_CATEGORIES));
        if ($session->registration !== SessionRegistration::None) {
            $marks[] = new CalendarMark(self::REGISTRATION_REQUIRED, CalendarTone::Plain);
        }
        if ($session->move !== null) {
            $marks[] = new CalendarMark('Moved', CalendarTone::Lacking);
        }
        if ($session->cancellation !== null) {
            $marks[] = new CalendarMark('Canceled', CalendarTone::Stopped);
        }

        return $marks;
    }

    /**
     * Where it is, as plain words: the area's name, "Online", or the words of a place elsewhere.
     *
     * @param  Answer  $session  The session.
     * @return string Empty where the server names no place.
     */
    private static function place(Answer $session): string
    {
        return match ($session->place?->type) {
            SessionPlaceType::Area => $session->place->area === null ? '' : $session->place->area->name,
            SessionPlaceType::Online => 'Online',
            SessionPlaceType::Elsewhere => $session->place->words ?? '',
            default => '',
        };
    }

    /**
     * How its seats stand, in words and as the dot's colour, from the server's own standing.
     *
     * @param  Answer  $session  The session.
     * @return array{0: ?string, 1: CalendarSeats}
     */
    private static function seats(Answer $session): array
    {
        if ($session->cancellation !== null) {
            return [null, CalendarSeats::NoSignUp];
        }
        $left = $session->seats->left ?? 0;
        $leftWords = $left === 1 ? '1 seat left' : $left.' seats left';

        return match ($session->seats?->status) {
            SessionSeatsStatus::NotNeeded => ['No sign-up needed', CalendarSeats::NoSignUp],
            SessionSeatsStatus::Many => [$leftWords, CalendarSeats::Plenty],
            SessionSeatsStatus::Few => [$leftWords, CalendarSeats::Few],
            SessionSeatsStatus::Full => ['Full', CalendarSeats::Full],
            default => [null, CalendarSeats::Plenty],
        };
    }

    /**
     * The price the caller pays, as the server says which: "Free" where it is zero; where the session offers
     * several pricing levels, "From" the least the caller would pay.
     *
     * @param  Answer  $session  The session.
     * @param  bool  $member  Whether the server says the caller pays the member's price, or the caller is outside the audience of a session for members, who is shown it.
     * @param  bool  $outside  Whether the caller is outside the audience of a session for members, who is shown the least member's price where it offers several levels.
     * @return ?string Null where the price is not stated.
     */
    private static function price(Answer $session, bool $member, bool $outside = false): ?string
    {
        if ($outside && $session->severalPricingLevels === true) {
            return SessionPanel::fromLeast($session, 'memberPrice');
        }
        if ($session->severalPricingLevels === true) {
            // Several levels: the least the caller would pay, as "From" that amount (EVT-43).
            return $session->lowestPrice === null ? null : 'From '.self::amount($session->lowestPrice);
        }
        $level = self::level($session);
        $own = $member ? $level?->memberPrice : $level?->nonmemberPrice;

        return $own === null ? null : self::amount($own);
    }

    /**
     * The session's one pricing level, where it offers one; null where none is given.
     *
     * @param  Answer  $session  The session.
     */
    private static function level(Answer $session): ?PricingLevel
    {
        foreach ($session->pricingLevels ?? [] as $level) {
            if (! $level->retired) {
                return $level;
            }
        }

        return null;
    }

    /**
     * The line small under the price: "member price" for a member, once, under the amount they pay, and
     * none under "Free", which says all there is; for anyone else, the member's price,
     * "members $160.00" or "members free". None for a session nobody registers for, nor where both prices
     * are free, nor where the session offers several pricing levels.
     *
     * @param  Answer  $session  The session.
     * @param  bool  $member  Whether the server says the caller pays the member's price.
     */
    private static function otherPrice(Answer $session, bool $member): ?string
    {
        if ($session->registration !== SessionRegistration::Here || $session->severalPricingLevels === true) {
            return null;
        }
        $level = self::level($session);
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
