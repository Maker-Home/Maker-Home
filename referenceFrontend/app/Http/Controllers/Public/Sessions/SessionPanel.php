<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\CalendarArea;
use App\ApiClient\Money;
use App\ApiClient\PricingLevel;
use App\ApiClient\ProgramAudience;
use App\ApiClient\ProgramType;
use App\ApiClient\RefusalCode;
use App\ApiClient\Session;
use App\ApiClient\SessionAsk;
use App\ApiClient\SessionInstructor;
use App\ApiClient\SessionNamed;
use App\ApiClient\SessionPlaceType;
use App\ApiClient\SessionPriceFor;
use App\ApiClient\SessionRegistration;
use App\ApiClient\SessionSeatsStatus;
use App\ApiClient\WaitlistMode;
use App\Enums\CalendarTone;
use App\Http\Controllers\Admin\Programs\ProgramWords;
use App\Http\Controllers\Public\Classes\PublicProgramCard;
use App\Support\Admin\MoneyAmount;
use App\Support\Admin\Sessions\SessionWords;
use App\Support\Portal\SessionRequestWords;
use App\Support\Portal\VersionBody;
use App\Support\Sessions\PricingLevelChoices;

/**
 * What one session's page shows (docs/design.md EVT-2, EVT-12, EVT-28), put in words from what readSession
 * answers, for public/sessions/panel.blade.php to draw. It works nothing out that the answer does not
 * hold but its length, from its start and its end: the seats are the server's limit and
 * seats left, the prices are the server's, and which price the caller pays is the server's `priceFor`. It
 * holds the words and decides nothing else.
 *
 * The first mark says how the session stands: "Drop-in" for one nobody registers for; otherwise its first
 * category, or its type where it names none. Its other
 * categories follow as plain marks, two at most, then who can come, as the program's page says it: for a
 * session for members "Members" first, in the teaching colour, as its program's page marks it. A program
 * is the definition of a class, so the mark says Class and never Program.
 *
 * Under the top, the panel draws the two sides only where people register here and the session is neither
 * canceled nor over; one line in place of them for a session nobody registers for; and nothing for one that is canceled or over, whose sentence stands in the top. What the
 * nonmember's side holds for a visitor is {@see NonmemberSide}; what the member's side holds for a person
 * signed in is {@see MemberSide}.
 *
 * A session for members is read whole by every caller (docs/design.md EVT-2). To a caller outside its
 * audience, a visitor or a person the server says it is not for (`yours.missing` with the code
 * `audienceExcludes`), the panel is the same with no Price among the facts, since they do not pay it, and in
 * place of the two sides, wherever it is neither canceled nor over, the side that offers joining
 * ({@see JoinSide}), for a visitor beside the member's price with "For members" and the sign-in.
 */
final readonly class SessionPanel
{
    /** The line in place of the sides for a session nobody registers for. */
    public const string JUST_COME = 'No sign-up needed. Just come.';

    /** What is said under the member's price to a caller outside the audience of a session for members. */
    public const string FOR_MEMBERS = 'for members';

    /** The seats fact for a session nobody registers for. */
    public const string NO_SIGN_UP = 'No sign-up needed';

    /** How a day is written on the page. */
    private const string DAY = 'D j F';

    /** How a time of day is written on the page. */
    private const string TIME = 'g:i a';

    /** What a person waiting reads where everyone on the waiting list is told of a seat that opens. */
    public const string WAITLIST_EVERYONE = 'When a seat opens, everyone waiting is told and the first to sign up has it.';

    /** What a person waiting reads where a seat that opens is offered in turn. */
    public const string WAITLIST_IN_TURN = 'When a seat opens, it is offered to the next in line.';

    /** The most categories drawn as plain marks after the first mark. */
    private const int MORE_MARKS = 2;

    /**
     * @param  string  $mark  The first mark's words.
     * @param  CalendarTone  $tone  The first mark's colour.
     * @param  list<string>  $marks  The categories drawn after it, as plain marks.
     * @param  list<string>  $who  Who can come, each a plain mark after the categories; none where the
     *                             session is open to everyone of every age.
     * @param  VersionBody  $text  The description, drawn as a document's text is.
     * @param  list<array{label: string, value: string|list<string>, attention: bool, instructors?: list<SessionInstructor>}>  $details  The facts under the picture ({@see self::getDetails()}).
     * @param  ?string  $asks  What the session asks, in the server's words; null for nothing.
     * @param  ?string  $notice  A move or a canceling, as one sentence; that it is over; null for none.
     * @param  bool  $sides  Whether the sides are drawn: people register here, and it is neither canceled nor over.
     * @param  ?string  $line  The one line drawn in place of the sides; null where there is none.
     * @param  ?string  $nonmemberPrice  The nonmember's price in words, "Free" for none to pay; null where none is stated.
     * @param  ?string  $memberPrice  The member's price in words; null where none is stated.
     * @param  bool  $memberFree  Whether the member's price is nothing, which is drawn green.
     * @param  ?string  $yourPrice  The price the server says the caller pays, in words; null where none is stated.
     * @param  bool  $yourPriceIsMembers  Whether that price is the member's.
     * @param  bool  $yourFree  Whether that price is nothing.
     * @param  ?string  $waitlist  To a person on its waiting list, how a seat that opens is given out; to anyone
     *                             else, until when a seat open is for the waiting list alone; null for neither.
     * @param  bool  $outside  Whether the caller is outside the audience of a session for members, so the
     *                         sides are the side that offers joining.
     */
    public function __construct(
        public string $mark,
        public CalendarTone $tone,
        public array $marks,
        public array $who,
        public VersionBody $text,
        public array $details,
        public ?string $asks,
        public ?string $notice,
        public bool $sides,
        public ?string $line,
        public ?string $nonmemberPrice,
        public ?string $memberPrice,
        public bool $memberFree,
        public ?string $yourPrice,
        public bool $yourPriceIsMembers,
        public bool $yourFree,
        public ?string $waitlist = null,
        public bool $outside = false,
    ) {}

    /**
     * The page's words for a session as readSession answers it.
     *
     * @param  Session  $session  The answer.
     * @param  \DateTimeZone  $zone  The organization's time zone, in which every time is shown.
     */
    public static function of(Session $session, \DateTimeZone $zone): self
    {
        $times = [$session->startsAt->setTimezone($zone), $session->endsAt->setTimezone($zone)];
        [$mark, $tone, $marks] = self::marks($session);
        $level = PricingLevelChoices::first($session);
        $several = PricingLevelChoices::several($session);
        $yours = $session->priceFor === SessionPriceFor::Member ? $level?->memberPrice : $level?->nonmemberPrice;
        $registration = $session->registration;
        $open = $session->cancellation === null && $session->over !== true;
        $outside = self::outside($session);

        return new self(
            mark: $mark,
            tone: $tone,
            marks: $marks,
            who: self::who($session),
            text: VersionBody::description($session->description),
            details: self::getDetails($session, $times, $outside),
            asks: ($session->asks ?? []) === [] ? null : implode(' ', array_map(static fn (SessionAsk $ask): string => self::sentence($ask->words), $session->asks ?? [])),
            notice: self::notice($session),
            sides: $open && ($outside || $registration === SessionRegistration::Here),
            line: match (true) {
                ! $open || $outside => null,
                $registration === SessionRegistration::None => self::JUST_COME,
                default => null,
            },
            nonmemberPrice: $several ? self::fromLeast($session, 'nonmemberPrice') : self::price($level?->nonmemberPrice),
            memberPrice: $several ? self::fromLeast($session, 'memberPrice') : self::price($level?->memberPrice),
            memberFree: ! $several && $level?->memberPrice?->amount === 0,
            yourPrice: $several ? ($session->lowestPrice === null ? null : 'From '.self::price($session->lowestPrice)) : self::price($yours),
            yourPriceIsMembers: $session->priceFor === SessionPriceFor::Member,
            yourFree: ! $several && $yours?->amount === 0,
            waitlist: $open && ! $outside ? self::waitlist($session, $zone) : null,
            outside: $outside,
        );
    }

    /**
     * Whether the caller is outside the audience of a session for members: a visitor, whom the server
     * prices as a nonmember, or a person signed in whom the server says it is not for.
     *
     * @param  Session  $session  The answer.
     */
    public static function outside(Session $session): bool
    {
        if ($session->whoCanCome->audience !== ProgramAudience::Members) {
            return false;
        }

        return $session->yours === null
            ? $session->priceFor === SessionPriceFor::Nonmember
            : $session->yours->registration === null && $session->yours->missing?->code === RefusalCode::AudienceExcludes->value;
    }

    /**
     * Who can come, as plain marks: as the program's page says it, "Members" first for a session for members.
     *
     * @param  Session  $session  The answer.
     * @return list<string>
     */
    private static function who(Session $session): array
    {
        $who = SessionRequestWords::whoCanCome($session->whoCanCome);
        if ($session->whoCanCome->audience !== ProgramAudience::Members) {
            return $who;
        }

        return [PublicProgramCard::MEMBERS, ...array_values(array_filter($who, static fn (string $words): bool => $words !== SessionRequestWords::FOR_MEMBERS))];
    }

    /**
     * The panel for a person an instructor lets in with a session walk-in code (docs/design.md EVT-40),
     * which lifts registration that has closed, a session that has started or ended, a full session and a
     * session for members: both sides are drawn wherever the session is not canceled and people register here,
     * or the answer does not say how they register; that it is over is not said, and
     * nothing of its waiting list. Where the code's read gives the price of its seat, that price is the
     * one drawn beside the person's side, the nonmember's and their own, "Free" for nothing. Where the
     * price cannot be said, no amount is drawn on either and nothing is called free.
     *
     * @param  Session  $session  The answer.
     * @param  ?Money  $seat  What the code's read says its seat costs this person, 0 for nothing; null
     *                        where the read gives no session, so the prices drawn are the session's own.
     * @param  bool  $unknown  Whether the read gives the session and no price that can be shown.
     */
    public function forWalkIn(Session $session, ?Money $seat = null, bool $unknown = false): self
    {
        $sides = $session->cancellation === null && in_array($session->registration, [SessionRegistration::Here, null], true);
        $drawn = $seat === null ? null : self::price($seat);

        return new self(
            mark: $this->mark, tone: $this->tone, marks: $this->marks, who: $this->who, text: $this->text, details: $this->details,
            asks: $this->asks,
            notice: $session->cancellation === null && $session->over === true ? null : $this->notice,
            sides: $sides, line: $sides ? null : $this->line,
            nonmemberPrice: $unknown ? null : ($seat === null ? $this->nonmemberPrice : $drawn), memberPrice: $this->memberPrice, memberFree: $this->memberFree,
            yourPrice: $unknown ? null : ($seat === null ? $this->yourPrice : $drawn), yourPriceIsMembers: $this->yourPriceIsMembers,
            yourFree: ! $unknown && ($seat === null ? $this->yourFree : $seat->amount === 0),
        );
    }

    /**
     * What the session's waiting list is to the caller (docs/design.md EVT-31): to a person waiting with no
     * seat for them yet, how a seat that opens is given out; to one with a seat offered, or free to sign up
     * for a seat open, nothing, since the member's side says it; to anyone else, where a seat open is for the
     * waiting list alone for a while, until when.
     *
     * @param  Session  $session  The answer.
     * @param  \DateTimeZone  $zone  The organization's time zone, in which the time is shown.
     */
    private static function waitlist(Session $session, \DateTimeZone $zone): ?string
    {
        $yours = $session->yours;
        $entry = $yours?->waitlistEntry;
        if ($yours !== null && $entry !== null && WaitlistWords::standing($entry)) {
            if (WaitlistWords::offered($entry) || $yours->mayRegister) {
                return null;
            }

            return $session->waitlistMode === WaitlistMode::InTurn ? self::WAITLIST_IN_TURN : self::WAITLIST_EVERYONE;
        }
        $until = $session->seats?->reservedForWaitlistUntil;
        if ($until === null) {
            return null;
        }
        $local = $until->setTimezone($zone);
        $today = (new \DateTimeImmutable('now', $zone))->format('Y-m-d') === $local->format('Y-m-d');

        return 'A seat is open for the waiting list until '.$local->format($today ? self::TIME : 'l j F \a\t '.self::TIME).'.';
    }

    /**
     * Words the server gives as a short mark ("Ages 16 and up") made a sentence, so that several read in a
     * row: a full stop where they end with none.
     *
     * @param  string  $words  The server's words.
     */
    private static function sentence(string $words): string
    {
        $words = rtrim($words);

        return $words === '' || in_array(substr($words, -1), ['.', '!', '?'], true) ? $words : $words.'.';
    }

    /**
     * One of the prices of a session that offers several pricing levels, as "From" the least of them; null
     * where no level states it (EVT-43).
     *
     * @param  Session  $session  The answer.
     * @param  string  $which  `memberPrice` or `nonmemberPrice`.
     */
    public static function fromLeast(Session $session, string $which): ?string
    {
        $prices = array_values(array_filter(array_map(static fn (PricingLevel $level): ?Money => $level->{$which}, PricingLevelChoices::offered($session)), static fn (?Money $price): bool => $price !== null));
        if ($prices === []) {
            return null;
        }
        usort($prices, static fn (Money $a, Money $b): int => $a->amount <=> $b->amount);

        return 'From '.self::price($prices[0]);
    }

    /**
     * An amount as the page shows it: "Free" for nothing, else as every page writes an amount (`$40.00`, `$12.50`).
     *
     * @param  ?Money  $money  The amount; null for none stated.
     */
    public static function price(?Money $money): ?string
    {
        if ($money === null) {
            return null;
        }

        return $money->amount === 0 ? 'Free' : MoneyAmount::shown($money->amount, $money->currency);
    }

    /**
     * The first mark, its colour, and the categories that follow it.
     *
     * @param  Session  $session  The answer.
     * @return array{0: string, 1: CalendarTone, 2: list<string>}
     */
    private static function marks(Session $session): array
    {
        $isClass = $session->type === ProgramType::ClassValue;
        $type = $isClass ? 'Class' : 'Event';
        $tone = $isClass ? CalendarTone::Teaching : CalendarTone::Plain;
        $categories = array_map(static fn (SessionNamed $category): string => $category->name, $session->categories ?? []);
        if ($session->registration === SessionRegistration::None) {
            return ['Drop-in', CalendarTone::Open, array_slice($categories, 0, self::MORE_MARKS)];
        }
        if ($categories === []) {
            return [$type, $tone, []];
        }

        return [$categories[0], $tone, array_slice($categories, 1, self::MORE_MARKS)];
    }

    /**
     * The facts under the picture: when, where, how long it lasts, the price and the member's price
     * of a session people register for, who can come, who teaches it, by name in the order answered, with each instructor as answered so the
     * page can draw the photo they gave, the seats and the materials fee, each where the answer holds it. No
     * Price for a caller outside the audience of a session for members, who does not pay it.
     *
     * @param  Session  $session  The answer.
     * @param  array{0: \DateTimeImmutable, 1: \DateTimeImmutable}  $times  Its start and its end, in the organization's zone.
     * @param  bool  $outside  Whether the caller is outside the audience of a session for members.
     * @return list<array{label: string, value: string|list<string>, attention: bool, instructors?: list<SessionInstructor>}>
     */
    private static function getDetails(Session $session, array $times, bool $outside): array
    {
        $details = [self::when($times)];
        $where = self::where($session);
        if ($where !== null) {
            $details[] = ['label' => 'Location', 'value' => $where, 'attention' => false];
        }
        $length = self::length($times);
        if ($length !== null) {
            $details[] = ['label' => 'Length', 'value' => $length, 'attention' => false];
        }
        $several = PricingLevelChoices::several($session);
        $level = PricingLevelChoices::first($session);
        // A session nobody registers for has no price to pay.
        $registers = $session->registration !== SessionRegistration::None;
        $price = $several ? self::fromLeast($session, 'nonmemberPrice') : self::price($level?->nonmemberPrice);
        if ($registers && ! $outside && $price !== null) {
            $details[] = ['label' => 'Price', 'value' => $price, 'attention' => false];
        }
        $memberPrice = $several ? self::fromLeast($session, 'memberPrice') : self::price($level?->memberPrice);
        if ($registers && $memberPrice !== null) {
            $details[] = ['label' => 'Member price', 'value' => $memberPrice, 'attention' => false];
        }
        $who = SessionRequestWords::whoCanCome($session->whoCanCome);
        if ($who !== []) {
            $details[] = ['label' => 'Who can come', 'value' => $who, 'attention' => false];
        }
        $instructors = $session->instructors ?? [];
        if ($instructors !== []) {
            $details[] = [
                'label' => count($instructors) === 1 ? 'Instructor' : 'Instructors',
                'value' => implode(', ', array_map(static fn (SessionInstructor $instructor): string => $instructor->name, $instructors)),
                'attention' => false,
                'instructors' => $instructors,
            ];
        }
        $seats = $session->seats;
        if ($session->registration === SessionRegistration::None) {
            $details[] = ['label' => 'Seats', 'value' => self::NO_SIGN_UP, 'attention' => false];
        } elseif ($session->registration === SessionRegistration::Here && $seats !== null && $seats->limit !== null && $seats->left !== null) {
            $full = $seats->status === SessionSeatsStatus::Full;
            $details[] = [
                'label' => 'Seats',
                'value' => $full ? 'Full' : $seats->left.' of '.$seats->limit.' left',
                'attention' => $full || $seats->status === SessionSeatsStatus::Few,
            ];
        }
        // A materials fee is a fact of a session with one level; with several, each choice says its own.
        $fee = $several ? null : $level?->materialsFee;
        if ($fee !== null && $fee->amount !== 0) {
            $details[] = ['label' => 'Materials', 'value' => MoneyAmount::shown($fee->amount, $fee->currency), 'attention' => false];
        }

        return $details;
    }

    /**
     * The fact that says when it is: its day and its times.
     *
     * @param  array{0: \DateTimeImmutable, 1: \DateTimeImmutable}  $times  Its start and its end, in the organization's zone.
     * @return array{label: string, value: list<string>, attention: bool}
     */
    private static function when(array $times): array
    {
        [$starts, $ends] = $times;

        return ['label' => 'When', 'value' => [
            $starts->format(self::DAY),
            $starts->format(self::TIME).' to '.$ends->format(self::TIME),
        ], 'attention' => false];
    }

    /**
     * How long it lasts, from its start and its end; null where it has no length.
     *
     * @param  array{0: \DateTimeImmutable, 1: \DateTimeImmutable}  $times  Its start and its end, in the organization's zone.
     */
    private static function length(array $times): ?string
    {
        $seconds = $times[1]->getTimestamp() - $times[0]->getTimestamp();

        return $seconds <= 0 ? null : ProgramWords::length($seconds);
    }

    /**
     * The line that says which areas it books and for which times (EVT-25), where it books more than one or
     * one for a part of it; null otherwise, where the place says it all.
     *
     * @param  Session  $session  The answer.
     * @param  \DateTimeZone  $zone  The organization's time zone, in which every time is shown.
     */
    public static function areas(Session $session, \DateTimeZone $zone): ?string
    {
        $areas = $session->areas ?? [];
        $parted = array_filter($areas, static fn (CalendarArea $area): bool => $area->startsAt !== null || $area->endsAt !== null);

        return count($areas) > 1 || $parted !== [] ? SessionWords::areas($areas, $zone) : null;
    }

    /**
     * Where the session is, as plain text: its area's name with, under it, the address the area takes, its own
     * or that of the area it is inside; online; or the words of a place elsewhere.
     *
     * @param  Session  $session  The answer.
     * @return string|list<string>|null Null where the answer names no place.
     */
    private static function where(Session $session): string|array|null
    {
        $place = $session->place;
        if ($place === null) {
            return null;
        }
        if ($place->type === SessionPlaceType::Area) {
            $address = $place->address;
            $name = $place->area?->name;
            if ($address === null || $name === null) {
                return $name;
            }

            return [$name, implode(', ', [...$address->lines, $address->city, $address->region.' '.$address->postalCode, $address->country])];
        }

        return $place->type === SessionPlaceType::Online ? 'Online' : $place->words;
    }

    /**
     * A canceling or a move as one sentence, with the reason the admin gave where the answer gives it; or
     * that it is over.
     *
     * @param  Session  $session  The answer.
     */
    private static function notice(Session $session): ?string
    {
        return match (true) {
            $session->cancellation !== null => 'Canceled: '.$session->cancellation->reason,
            $session->over === true => 'This session is over.',
            $session->move !== null => 'Moved: '.$session->move->reason,
            default => null,
        };
    }
}
