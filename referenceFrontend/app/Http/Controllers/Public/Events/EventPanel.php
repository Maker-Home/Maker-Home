<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\CalendarAsk;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarInstructor;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\CalendarNamed;
use App\ApiClient\EventPlaceType;
use App\ApiClient\EventPriceFor;
use App\ApiClient\EventRegistration;
use App\ApiClient\EventSeatsStanding;
use App\ApiClient\EventType;
use App\ApiClient\Money;
use App\ApiClient\PricingLevel;
use App\ApiClient\WaitlistMode;
use App\Enums\CalendarTone;
use App\Http\Controllers\Admin\Courses\CourseWords;
use App\Support\Admin\MoneyAmount;
use App\Support\Events\PricingLevelChoices;
use App\Support\Portal\ClassRequestWords;

/**
 * What one event's page shows (docs/design.md EVT-2, EVT-12, EVT-28), put in words from what readEvent
 * answers, for public/events/panel.blade.php to draw. It works nothing out that the answer does not
 * hold but the length of a meeting, from its start and its end: the seats are the server's limit and
 * seats left, the prices are the server's, and which price the caller pays is the server's `priceFor`. It
 * holds the words and decides nothing else.
 *
 * The first mark says how the event stands: "Drop-in" for one nobody registers for; for an event of
 * several meetings its type and the count ("Class · 4 Wednesdays", or "Class · 3 meetings" where they
 * fall on different weekdays); otherwise its first category, or its type where it names none. Its other
 * categories follow as plain marks, two at most, then who can come, as the course's page says it. A course
 * is the definition of a class, so the mark says Class and never Course.
 *
 * Under the top, the panel draws the two sides only where people register here and the event is neither
 * canceled nor over; one line in place of them for an event nobody registers for; and nothing for one that is canceled or over, whose sentence stands in the top. What the
 * nonmember's side holds for a visitor is {@see NonmemberSide}; what the member's side holds for a person
 * signed in is {@see MemberSide}. An event for members that the server answers
 * in its short form is its title and when it is alone ({@see self::forMembers()}).
 */
final readonly class EventPanel
{
    /** The line in place of the sides for an event nobody registers for. */
    public const string JUST_COME = 'No sign-up needed. Just come.';

    /** The one mark of an event for members that the server answers in its short form. */
    public const string FOR_MEMBERS = 'For members';

    /** What the panel says of an event for members where the server gives no words of its own. */
    public const string MEMBERS_ONLY = 'This is for members.';

    /** The seats fact for an event nobody registers for. */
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
     *                             event is open to everyone of every age.
     * @param  list<string>  $text  The description, one paragraph a line, as plain text.
     * @param  list<array{label: string, value: string|list<string>, attention: bool, instructors?: list<CalendarInstructor>}>  $details  The facts under the picture ({@see self::getDetails()}).
     * @param  ?string  $meetingDays  For an event of several meetings, the line that names each one's day.
     * @param  ?string  $asks  What the event asks, in the server's words; null for nothing.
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
     */
    public function __construct(
        public string $mark,
        public CalendarTone $tone,
        public array $marks,
        public array $who,
        public array $text,
        public array $details,
        public ?string $meetingDays,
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
    ) {}

    /**
     * The page's words for an event as readEvent answers it.
     *
     * @param  CalendarEvent  $event  The answer.
     * @param  \DateTimeZone  $zone  The organization's time zone, in which every time is shown.
     */
    public static function of(CalendarEvent $event, \DateTimeZone $zone): self
    {
        $meetings = array_map(static fn (CalendarMeeting $meeting): array => [
            $meeting->startsAt->setTimezone($zone),
            $meeting->endsAt->setTimezone($zone),
        ], $event->meetings);
        [$mark, $tone, $marks] = self::marks($event, $meetings);
        $level = PricingLevelChoices::first($event);
        $several = PricingLevelChoices::several($event);
        $yours = $event->priceFor === EventPriceFor::Member ? $level?->memberPrice : $level?->nonmemberPrice;
        $registration = $event->registration;
        $open = $event->cancellation === null && $event->over !== true;

        return new self(
            mark: $mark,
            tone: $tone,
            marks: $marks,
            who: ClassRequestWords::whoCanCome($event->whoCanCome),
            text: self::paragraphs($event->description ?? ''),
            details: self::getDetails($event, $meetings),
            meetingDays: self::meetingDays($meetings),
            asks: ($event->asks ?? []) === [] ? null : implode(' ', array_map(static fn (CalendarAsk $ask): string => self::sentence($ask->words), $event->asks ?? [])),
            notice: self::notice($event),
            sides: $open && $registration === EventRegistration::Here,
            line: match (true) {
                ! $open => null,
                $registration === EventRegistration::None => self::JUST_COME,
                default => null,
            },
            nonmemberPrice: $several ? self::fromLeast($event, 'nonmemberPrice') : self::price($level?->nonmemberPrice),
            memberPrice: $several ? self::fromLeast($event, 'memberPrice') : self::price($level?->memberPrice),
            memberFree: ! $several && $level?->memberPrice?->amount === 0,
            yourPrice: $several ? ($event->lowestPrice === null ? null : 'From '.self::price($event->lowestPrice)) : self::price($yours),
            yourPriceIsMembers: $event->priceFor === EventPriceFor::Member,
            yourFree: ! $several && $yours?->amount === 0,
            waitlist: $open ? self::waitlist($event, $zone) : null,
        );
    }

    /**
     * The panel for a person an instructor lets in with an event walk-in code (docs/design.md EVT-40),
     * which lifts registration that has closed, an event that has started or ended, a full event and an
     * event for members: both sides are drawn wherever the event is not canceled and people register here,
     * or the server's short answer does not say how they register; that it is over is not said, and
     * nothing of its waiting list. Where the code's read gives the price of its seat, that price is the
     * one drawn beside the person's side, the nonmember's and their own, "Free" for nothing. Where the
     * price cannot be said, no amount is drawn on either and nothing is called free.
     *
     * @param  CalendarEvent  $event  The answer, whole or short.
     * @param  ?Money  $seat  What the code's read says its seat costs this person, 0 for nothing; null
     *                        where the read gives no event, so the prices drawn are the event's own.
     * @param  bool  $unknown  Whether the read gives the event and no price that can be shown.
     */
    public function forWalkIn(CalendarEvent $event, ?Money $seat = null, bool $unknown = false): self
    {
        $sides = $event->cancellation === null && in_array($event->registration, [EventRegistration::Here, null], true);
        $drawn = $seat === null ? null : self::price($seat);

        return new self(
            mark: $this->mark, tone: $this->tone, marks: $this->marks, who: $this->who, text: $this->text, details: $this->details,
            meetingDays: $this->meetingDays, asks: $this->asks,
            notice: $event->cancellation === null && $event->over === true ? null : $this->notice,
            sides: $sides, line: $sides ? null : $this->line,
            nonmemberPrice: $unknown ? null : ($seat === null ? $this->nonmemberPrice : $drawn), memberPrice: $this->memberPrice, memberFree: $this->memberFree,
            yourPrice: $unknown ? null : ($seat === null ? $this->yourPrice : $drawn), yourPriceIsMembers: $this->yourPriceIsMembers,
            yourFree: ! $unknown && ($seat === null ? $this->yourFree : $seat->amount === 0),
        );
    }

    /**
     * What the event's waiting list is to the caller (docs/design.md EVT-31): to a person waiting with no
     * seat for them yet, how a seat that opens is given out; to one with a seat offered, or free to sign up
     * for a seat open, nothing, since the member's side says it; to anyone else, where a seat open is for the
     * waiting list alone for a while, until when.
     *
     * @param  CalendarEvent  $event  The answer.
     * @param  \DateTimeZone  $zone  The organization's time zone, in which the time is shown.
     */
    private static function waitlist(CalendarEvent $event, \DateTimeZone $zone): ?string
    {
        $yours = $event->yours;
        $entry = $yours?->waitlistEntry;
        if ($yours !== null && $entry !== null && WaitlistWords::standing($entry)) {
            if (WaitlistWords::offered($entry) || $yours->mayRegister) {
                return null;
            }

            return $event->waitlistMode === WaitlistMode::InTurn ? self::WAITLIST_IN_TURN : self::WAITLIST_EVERYONE;
        }
        $until = $event->seats?->reservedForWaitlistUntil;
        if ($until === null) {
            return null;
        }
        $local = $until->setTimezone($zone);
        $today = (new \DateTimeImmutable('now', $zone))->format('Y-m-d') === $local->format('Y-m-d');

        return 'A seat is open for the waiting list until '.$local->format($today ? self::TIME : 'l j F \a\t '.self::TIME).'.';
    }

    /**
     * The page's words for an event for members that the server answered in its short form, to a caller
     * outside its audience (docs/design.md EVT-2, R402): the one mark "For members", and when it is; no
     * place, no seats, no price and no sides, which the answer does not hold.
     *
     * @param  CalendarEvent  $event  The short answer.
     * @param  \DateTimeZone  $zone  The organization's time zone, in which every time is shown.
     */
    public static function forMembers(CalendarEvent $event, \DateTimeZone $zone): self
    {
        $meetings = array_map(static fn (CalendarMeeting $meeting): array => [
            $meeting->startsAt->setTimezone($zone),
            $meeting->endsAt->setTimezone($zone),
        ], $event->meetings);
        $when = self::when($meetings);

        return new self(
            mark: self::FOR_MEMBERS,
            tone: CalendarTone::Plain,
            marks: [],
            who: array_values(array_diff(ClassRequestWords::whoCanCome($event->whoCanCome), [self::FOR_MEMBERS])),
            text: [],
            details: $when === null ? [] : [$when],
            meetingDays: self::meetingDays($meetings),
            asks: null,
            notice: null,
            sides: false,
            line: null,
            nonmemberPrice: null,
            memberPrice: null,
            memberFree: false,
            yourPrice: null,
            yourPriceIsMembers: false,
            yourFree: false,
        );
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
     * One of the prices of an event that offers several pricing levels, as "From" the least of them; null
     * where no level states it (EVT-43).
     *
     * @param  CalendarEvent  $event  The answer.
     * @param  string  $which  `memberPrice` or `nonmemberPrice`.
     */
    public static function fromLeast(CalendarEvent $event, string $which): ?string
    {
        $prices = array_values(array_filter(array_map(static fn (PricingLevel $level): ?Money => $level->{$which}, PricingLevelChoices::offered($event)), static fn (?Money $price): bool => $price !== null));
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
     * @param  CalendarEvent  $event  The answer.
     * @param  list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>  $meetings  Its meetings, in the organization's zone.
     * @return array{0: string, 1: CalendarTone, 2: list<string>}
     */
    private static function marks(CalendarEvent $event, array $meetings): array
    {
        $isClass = $event->type === EventType::ClassValue;
        $type = $isClass ? 'Class' : 'Event';
        $tone = $isClass ? CalendarTone::Teaching : CalendarTone::Plain;
        $categories = array_map(static fn (CalendarNamed $category): string => $category->name, $event->categories ?? []);
        if ($event->registration === EventRegistration::None) {
            return ['Drop-in', CalendarTone::Open, array_slice($categories, 0, self::MORE_MARKS)];
        }
        if (count($meetings) > 1) {
            $weekdays = array_unique(array_map(static fn (array $meeting): string => $meeting[0]->format('l'), $meetings));
            $count = count($weekdays) === 1 ? count($meetings).' '.reset($weekdays).'s' : count($meetings).' meetings';

            return [$type.' · '.$count, $tone, array_slice($categories, 0, self::MORE_MARKS)];
        }
        if ($categories === []) {
            return [$type, $tone, []];
        }

        return [$categories[0], $tone, array_slice($categories, 1, self::MORE_MARKS)];
    }

    /**
     * The facts under the picture: when, where, how long a meeting lasts, the price and the member's price
     * of an event people register for, who can come, who teaches it, by name in the order answered, with each instructor as answered so the
     * page can draw the photo they gave, the seats and the materials fee, each where the answer holds it.
     *
     * @param  CalendarEvent  $event  The answer.
     * @param  list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>  $meetings  Its meetings, in the organization's zone.
     * @return list<array{label: string, value: string|list<string>, attention: bool, instructors?: list<CalendarInstructor>}>
     */
    private static function getDetails(CalendarEvent $event, array $meetings): array
    {
        $details = [];
        $when = self::when($meetings);
        if ($when !== null) {
            $details[] = $when;
        }
        $where = self::where($event);
        if ($where !== null) {
            $details[] = ['label' => 'Location', 'value' => $where, 'attention' => false];
        }
        $length = self::length($meetings);
        if ($length !== null) {
            $details[] = ['label' => 'Length', 'value' => $length, 'attention' => false];
        }
        $several = PricingLevelChoices::several($event);
        $level = PricingLevelChoices::first($event);
        // An event nobody registers for has no price to pay.
        $registers = $event->registration !== EventRegistration::None;
        $price = $several ? self::fromLeast($event, 'nonmemberPrice') : self::price($level?->nonmemberPrice);
        if ($registers && $price !== null) {
            $details[] = ['label' => 'Price', 'value' => $price, 'attention' => false];
        }
        $memberPrice = $several ? self::fromLeast($event, 'memberPrice') : self::price($level?->memberPrice);
        if ($registers && $memberPrice !== null) {
            $details[] = ['label' => 'Member price', 'value' => $memberPrice, 'attention' => false];
        }
        $who = ClassRequestWords::whoCanCome($event->whoCanCome);
        if ($who !== []) {
            $details[] = ['label' => 'Who can come', 'value' => $who, 'attention' => false];
        }
        $instructors = $event->instructors ?? [];
        if ($instructors !== []) {
            $details[] = [
                'label' => count($instructors) === 1 ? 'Instructor' : 'Instructors',
                'value' => implode(', ', array_map(static fn (CalendarInstructor $instructor): string => $instructor->name, $instructors)),
                'attention' => false,
                'instructors' => $instructors,
            ];
        }
        $seats = $event->seats;
        if ($event->registration === EventRegistration::None) {
            $details[] = ['label' => 'Seats', 'value' => self::NO_SIGN_UP, 'attention' => false];
        } elseif ($event->registration === EventRegistration::Here && $seats !== null && $seats->limit !== null && $seats->left !== null) {
            $full = $seats->standing === EventSeatsStanding::Full;
            $details[] = [
                'label' => 'Seats',
                'value' => $full ? 'Full' : $seats->left.' of '.$seats->limit.' left',
                'attention' => $full || $seats->standing === EventSeatsStanding::Few,
            ];
        }
        // A materials fee is a fact of an event with one level; with several, each choice says its own.
        $fee = $several ? null : $level?->materialsFee;
        if ($fee !== null && $fee->amount !== 0) {
            $details[] = ['label' => 'Materials', 'value' => MoneyAmount::shown($fee->amount, $fee->currency), 'attention' => false];
        }

        return $details;
    }

    /**
     * The fact that says when it is: the first meeting's day, from that day for a series, and its times.
     *
     * @param  list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>  $meetings  Its meetings, in the organization's zone.
     * @return ?array{label: string, value: list<string>, attention: bool} Null for an event with no meeting.
     */
    private static function when(array $meetings): ?array
    {
        if ($meetings === []) {
            return null;
        }
        [$starts, $ends] = $meetings[0];

        return ['label' => 'When', 'value' => [
            (count($meetings) > 1 ? 'From ' : '').$starts->format(self::DAY),
            $starts->format(self::TIME).' to '.$ends->format(self::TIME),
        ], 'attention' => false];
    }

    /**
     * How long a meeting lasts, from its start and its end, "each" where there are several; null where
     * there is none, or where its meetings last differently.
     *
     * @param  list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>  $meetings  Its meetings, in the organization's zone.
     */
    private static function length(array $meetings): ?string
    {
        $lengths = array_unique(array_map(static fn (array $meeting): int => $meeting[1]->getTimestamp() - $meeting[0]->getTimestamp(), $meetings));
        if (count($lengths) !== 1 || reset($lengths) <= 0) {
            return null;
        }

        return CourseWords::length(reset($lengths)).(count($meetings) > 1 ? ' each' : '');
    }

    /**
     * For an event of several meetings, the line that names each one's day.
     *
     * @param  list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>  $meetings  Its meetings, in the organization's zone.
     */
    private static function meetingDays(array $meetings): ?string
    {
        return count($meetings) > 1
            ? 'Meets on '.self::joined(array_map(static fn (array $meeting): string => $meeting[0]->format(self::DAY), $meetings)).'.'
            : null;
    }

    /**
     * Where the event is, as plain text: its area's name with, under it, the address the area takes, its own
     * or that of the area it is inside; online; or the words of a place elsewhere.
     *
     * @param  CalendarEvent  $event  The answer.
     * @return string|list<string>|null Null where the answer names no place.
     */
    private static function where(CalendarEvent $event): string|array|null
    {
        $place = $event->place;
        if ($place === null) {
            return null;
        }
        if ($place->type === EventPlaceType::Area) {
            $address = $place->address;
            $name = $place->area?->name;
            if ($address === null || $name === null) {
                return $name;
            }

            return [$name, implode(', ', [...$address->lines, $address->city, $address->region.' '.$address->postalCode, $address->country])];
        }

        return $place->type === EventPlaceType::Online ? 'Online' : $place->words;
    }

    /**
     * A canceling or a move as one sentence, with the reason the admin gave where the answer gives it; or
     * that it is over.
     *
     * @param  CalendarEvent  $event  The answer.
     */
    private static function notice(CalendarEvent $event): ?string
    {
        return match (true) {
            $event->cancellation !== null => 'Canceled: '.$event->cancellation->reason,
            $event->over === true => 'This event is over.',
            $event->move !== null => $event->move->reason === null ? 'This event has moved.' : 'Moved: '.$event->move->reason,
            default => null,
        };
    }

    /**
     * The description as paragraphs, one a line, empty lines left out.
     *
     * @param  string  $description  The plain text.
     * @return list<string>
     */
    private static function paragraphs(string $description): array
    {
        $lines = preg_split('/\R/u', $description) ?: [];

        return array_values(array_filter(array_map(trim(...), $lines), static fn (string $line): bool => $line !== ''));
    }

    /**
     * Words joined as a sentence joins them: "a, b and c".
     *
     * @param  list<string>  $words  The words, at least two.
     */
    private static function joined(array $words): string
    {
        $last = array_pop($words);

        return implode(', ', $words).' and '.$last;
    }
}
