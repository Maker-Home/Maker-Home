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
 * text, its categories, who can come, whether agreements are asked, its pricing levels, its length and its seats;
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
     * @param  list<PricingLevelInput>  $pricingLevels  A general event's pricing levels offered, in order, one or more (EVT-43); none for a class.
     * @param  ?int  $lengthSeconds  How long a general event's meeting lasts where its end is not given; null for a class.
     * @param  ?int  $cancelHoursBefore  The hours before its first meeting until which a cancel gives back everything; null for the settings'.
     * @param  ?int  $refundPercentAfter  The share given back after that, in whole percent; null for the settings'.
     * @param  ?\DateTimeImmutable  $registrationClosesAt  When registration closes; null for when the first meeting starts.
     * @param  int  $guestLimit  How many guests one registration may bring, as set, 0 to 8: taken only while the event qualifies.
     * @param  ?WaitlistMode  $waitlistMode  How its waiting list works, as it states it; null for the organization's default.
     * @param  ?int  $pricingLevelChangeHoursBefore  Until how many hours before a general event's first meeting a person changes the pricing level of their own registration; null where a person may not, and for a class (EVT-44).
     * @param  bool  $keepsMaterialsFee  Whether a general event keeps the materials fee when a person cancels after the time for changing the pricing level; false for a class (EVT-7).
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
        public array $pricingLevels,
        public ?int $lengthSeconds,
        public ?int $cancelHoursBefore = null,
        public ?int $refundPercentAfter = null,
        public ?\DateTimeImmutable $registrationClosesAt = null,
        public int $guestLimit = 0,
        public ?WaitlistMode $waitlistMode = null,
        public ?int $pricingLevelChangeHoursBefore = null,
        public bool $keepsMaterialsFee = false,
    ) {}

    /**
     * The facts made consistent (decision 15 of the plan): the prices of each level and the seats as
     * {@see pricesOf()} and {@see seatsOf()} leave them, and a class states none of its course's facts, its
     * pricing levels, length and seats among them.
     *
     * @param  string  $currency  The organization's currency, for a price of zero.
     * @param  EventAudience  $audience  Who it is for: a general event's own, or a class's course's.
     */
    public function settled(string $currency, EventAudience $audience): self
    {
        $class = $this->courseKey !== null;
        $levels = [];
        foreach ($class ? [] : $this->pricingLevels as $level) {
            [$member, $nonmember, $materials] = self::pricesOf($this->registration, $this->private, $audience, $currency, $level->memberPrice, $level->nonmemberPrice, $level->materialsFee);
            $levels[] = $level->withPrices($member, $nonmember, $materials);
        }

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
            $class ? null : self::seatsOf($this->registration, $this->seats),
            $levels,
            $class ? null : $this->lengthSeconds,
            $this->cancelHoursBefore,
            $this->refundPercentAfter,
            $this->registrationClosesAt,
            $this->guestLimit,
            $this->waitlistMode,
            $class ? null : $this->pricingLevelChangeHoursBefore,
            ! $class && $this->keepsMaterialsFee,
        );
    }

    /**
     * One pricing level's prices as how a person comes and who it is for leave them, the one rule for a
     * general event's own levels and a class's course's (EVT-1, EVT-5, EVT-43, P6): an event nobody
     * registers for takes no payment, so its prices are zero and it has no materials fee; and an event for
     * members, or a private one, states no nonmember's price.
     *
     * @param  EventRegistration  $registration  How a person comes.
     * @param  bool  $private  Whether it is private.
     * @param  EventAudience  $audience  Who it is for.
     * @param  string  $currency  The organization's currency, for a price of zero.
     * @param  ?Money  $member  The member's price stated; null for none.
     * @param  ?Money  $nonmember  The nonmember's price stated; null for none.
     * @param  ?Money  $materials  The materials fee stated; null for none.
     * @return array{0: ?Money, 1: ?Money, 2: ?Money} The member's price, the nonmember's and the materials fee.
     */
    public static function pricesOf(EventRegistration $registration, bool $private, EventAudience $audience, string $currency, ?Money $member, ?Money $nonmember, ?Money $materials): array
    {
        [$member, $nonmember, $materials] = match ($registration) {
            EventRegistration::None => [new Money(0, $currency), new Money(0, $currency), null],
            EventRegistration::Here => [$member, $nonmember, $materials],
        };
        if ($audience !== EventAudience::Everyone || $private) {
            $nonmember = null;
        }

        return [$member, $nonmember, $materials];
    }

    /**
     * An event's seats as how a person comes leaves them: an event nobody registers for has no seat limit.
     *
     * @param  EventRegistration  $registration  How a person comes.
     * @param  ?int  $seats  The seats stated; null for no limit.
     */
    public static function seatsOf(EventRegistration $registration, ?int $seats): ?int
    {
        return $registration === EventRegistration::Here ? $seats : null;
    }

    /**
     * Whether some pricing levels limit their event's seats, which is so where one of them has a number
     * (EVT-43): the event then has no number of its own.
     *
     * @param  list<PricingLevelFacts|PricingLevelInput>  $levels  The levels offered.
     */
    public static function limitedByLevels(array $levels): bool
    {
        foreach ($levels as $level) {
            if ($level->limit !== null) {
                return true;
            }
        }

        return false;
    }

    /**
     * An event's seats, the one rule for a general event and a class (EVT-6, EVT-43): its own number, or,
     * where its levels have numbers, their numbers together, with no limit where one of them has none; and
     * none where nobody registers.
     *
     * @param  EventRegistration  $registration  How a person comes.
     * @param  ?int  $seats  Its own number; null for none.
     * @param  list<PricingLevelFacts|PricingLevelInput>  $levels  Its levels offered.
     */
    public static function seatsFor(EventRegistration $registration, ?int $seats, array $levels): ?int
    {
        if (! self::limitedByLevels($levels)) {
            return self::seatsOf($registration, $seats);
        }
        $sum = 0;
        foreach ($levels as $level) {
            if ($level->limit === null) {
                return null;
            }
            $sum += $level->limit;
        }

        return self::seatsOf($registration, $sum);
    }

    /**
     * The same facts for another event made from them, as a repeat or an event started from this one: each
     * pricing level a copy, a level of its own with no id, carrying the tax classes of its lines where
     * asked.
     *
     * @param  bool  $keepTaxClasses  Whether each copy carries the classes its lines are set apart in, as a repeat does (PAY-67).
     */
    public function asCopy(bool $keepTaxClasses): self
    {
        $levels = array_map(static fn (PricingLevelInput $level): PricingLevelInput => new PricingLevelInput(null, $level->name, $level->description, $level->memberPrice, $level->nonmemberPrice, $level->materialsFee, $level->limit,
            $keepTaxClasses ? $level->seatTaxClassKey : null, $keepTaxClasses ? $level->seatTaxClassAdvisedBy : null, $keepTaxClasses ? $level->materialsFeeTaxClassKey : null, $keepTaxClasses ? $level->materialsFeeTaxClassAdvisedBy : null), $this->pricingLevels);

        return new self($this->title, $this->description, $this->categoryKeys, $this->courseKey, $this->whoCanCome, $this->agreementsAsked, $this->private, $this->note, $this->registration, $this->seats, $levels, $this->lengthSeconds, $this->cancelHoursBefore, $this->refundPercentAfter, $this->registrationClosesAt, $this->guestLimit, $this->waitlistMode, $this->pricingLevelChangeHoursBefore, $this->keepsMaterialsFee);
    }

    /**
     * The same facts with registration closing at another moment, as a repeat moved by some days has it.
     *
     * @param  ?\DateTimeImmutable  $closesAt  The moment; null for when the first meeting starts.
     */
    public function closingAt(?\DateTimeImmutable $closesAt): self
    {
        return new self($this->title, $this->description, $this->categoryKeys, $this->courseKey, $this->whoCanCome, $this->agreementsAsked, $this->private, $this->note, $this->registration, $this->seats, $this->pricingLevels, $this->lengthSeconds, $this->cancelHoursBefore, $this->refundPercentAfter, $closesAt, $this->guestLimit, $this->waitlistMode, $this->pricingLevelChangeHoursBefore, $this->keepsMaterialsFee);
    }
}
