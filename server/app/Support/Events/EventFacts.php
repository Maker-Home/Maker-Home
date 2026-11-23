<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\Events\EventAudience;
use App\Enums\Events\EventRegistration;
use App\Enums\Events\WaitlistMode;
use App\Support\EventGround\WhoCanCome;
use App\Support\Memberships\Money;

/**
 * An event's own facts, whole, as they are written (docs/design.md EVT-1, EVT-5, EVT-12, EVT-28, EVT-29,
 * R570): everything of it but its times, its place and its moments. A general event states its title, its
 * text, its categories, who can come, whether agreements are asked, its prices, its materials fee, its length and its seats;
 * a class states none of them, since they are its course's, and holds only what is its own: whether it is
 * private, a note, how a person comes, its terms, when registration closes, the guests and how its
 * waiting list works. It is kept
 * consistent with how a person comes and who it is for by {@see settled()}.
 */
final readonly class EventFacts
{
    /**
     * @param  ?string  $title  A general event's name; null for a class.
     * @param  ?string  $description  A general event's plain text; null for a class.
     * @param  list<int>  $categoryKeys  A general event's categories' row keys, one to eight; none for a class.
     * @param  ?int  $courseKey  The row key of its course; null for a general event.
     * @param  ?WhoCanCome  $whoCanCome  Who can come to a general event; null for a class.
     * @param  ?bool  $agreementsAsked  Whether a general event asks the agreements the place it is held in requires; null for a class.
     * @param  bool  $private  Whether it is a private use of an area.
     * @param  ?string  $note  A word for this one event; null for none.
     * @param  EventRegistration  $registration  How a person comes.
     * @param  ?int  $seats  How many people may attend a general event; null for no limit, and for a class.
     * @param  ?Money  $memberPrice  A general event's member's price; null for none, and for a class.
     * @param  ?Money  $nonmemberPrice  A general event's nonmember's price; null for none, and for a class.
     * @param  ?Money  $materialsFee  A general event's materials fee; null for none, and for a class.
     * @param  ?int  $lengthSeconds  How long a general event's meeting lasts where its end is not given; null for a class.
     * @param  ?int  $cancelHoursBefore  The hours before its first meeting until which a cancel gives back everything; null for the settings'.
     * @param  ?int  $refundPercentAfter  The share given back after that, in whole percent; null for the settings'.
     * @param  ?\DateTimeImmutable  $registrationClosesAt  When registration closes; null for when the first meeting starts.
     * @param  int  $guestLimit  How many guests one registration may bring, as set, 0 to 8: taken only while the event qualifies.
     * @param  ?WaitlistMode  $waitlistMode  How its waiting list works, as it states it; null for the organization's default.
     */
    public function __construct(
        public ?string $title,
        public ?string $description,
        public array $categoryKeys,
        public ?int $courseKey,
        public ?WhoCanCome $whoCanCome,
        public ?bool $agreementsAsked,
        public bool $private,
        public ?string $note,
        public EventRegistration $registration,
        public ?int $seats,
        public ?Money $memberPrice,
        public ?Money $nonmemberPrice,
        public ?Money $materialsFee,
        public ?int $lengthSeconds,
        public ?int $cancelHoursBefore = null,
        public ?int $refundPercentAfter = null,
        public ?\DateTimeImmutable $registrationClosesAt = null,
        public int $guestLimit = 0,
        public ?WaitlistMode $waitlistMode = null,
    ) {}

    /**
     * The facts made consistent (decision 15 of the plan): the prices and seats as {@see pricesAndSeats()}
     * leaves them, and a class states none of its course's facts, its prices, materials fee, length and
     * seats among them.
     *
     * @param  string  $currency  The organization's currency, for a price of zero.
     * @param  EventAudience  $audience  Who it is for: a general event's own, or a class's course's.
     */
    public function settled(string $currency, EventAudience $audience): self
    {
        $class = $this->courseKey !== null;
        [$member, $nonmember, $materials, $seats] = $class ? [null, null, null, null] : self::pricesAndSeats($this->registration, $this->private, $audience, $currency, $this->memberPrice, $this->nonmemberPrice, $this->materialsFee, $this->seats);

        return new self(
            $class ? null : $this->title,
            $class ? null : $this->description,
            $class ? [] : array_values(array_unique($this->categoryKeys)),
            $this->courseKey,
            $class ? null : $this->whoCanCome,
            $class ? null : $this->agreementsAsked,
            $this->private,
            $this->note,
            $this->registration,
            $seats,
            $member,
            $nonmember,
            $materials,
            $class ? null : $this->lengthSeconds,
            $this->cancelHoursBefore,
            $this->refundPercentAfter,
            $this->registrationClosesAt,
            $this->guestLimit,
            $this->waitlistMode,
        );
    }

    /**
     * An event's prices and seats as how a person comes and who it is for leave them, the one rule for a
     * general event's own and a class's course's (EVT-1, EVT-5, P6): an event nobody registers for takes
     * no payment, so its prices are zero, it has no materials fee and no seat limit; an event a person signs
     * up for elsewhere states no price and no limit here; and an event for members, or a private one,
     * states no nonmember's price.
     *
     * @param  EventRegistration  $registration  How a person comes.
     * @param  bool  $private  Whether it is private.
     * @param  EventAudience  $audience  Who it is for.
     * @param  string  $currency  The organization's currency, for a price of zero.
     * @param  ?Money  $member  The member's price stated; null for none.
     * @param  ?Money  $nonmember  The nonmember's price stated; null for none.
     * @param  ?Money  $materials  The materials fee stated; null for none.
     * @param  ?int  $seats  The seats stated; null for no limit.
     * @return array{0: ?Money, 1: ?Money, 2: ?Money, 3: ?int} The member's price, the nonmember's, the materials fee and the seats.
     */
    public static function pricesAndSeats(EventRegistration $registration, bool $private, EventAudience $audience, string $currency, ?Money $member, ?Money $nonmember, ?Money $materials, ?int $seats): array
    {
        [$member, $nonmember, $materials, $seats] = match ($registration) {
            EventRegistration::None => [new Money(0, $currency), new Money(0, $currency), null, null],
            EventRegistration::Elsewhere => [null, null, null, null],
            EventRegistration::Here => [$member, $nonmember, $materials, $seats],
        };
        if ($audience !== EventAudience::Everyone || $private) {
            $nonmember = null;
        }

        return [$member, $nonmember, $materials, $seats];
    }

    /**
     * The same facts with registration closing at another moment, as a repeat moved by some days has it.
     *
     * @param  ?\DateTimeImmutable  $closesAt  The moment; null for when the first meeting starts.
     */
    public function closingAt(?\DateTimeImmutable $closesAt): self
    {
        return new self($this->title, $this->description, $this->categoryKeys, $this->courseKey, $this->whoCanCome, $this->agreementsAsked, $this->private, $this->note, $this->registration, $this->seats, $this->memberPrice, $this->nonmemberPrice, $this->materialsFee, $this->lengthSeconds, $this->cancelHoursBefore, $this->refundPercentAfter, $closesAt, $this->guestLimit, $this->waitlistMode);
    }
}
