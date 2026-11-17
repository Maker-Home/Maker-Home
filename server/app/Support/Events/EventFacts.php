<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\Events\EventAudience;
use App\Enums\Events\EventRegistration;
use App\Support\EventGround\WhoCanCome;
use App\Support\Memberships\Money;

/**
 * An event's own facts, whole, as they are written (docs/design.md EVT-1, EVT-5, EVT-12, EVT-28, EVT-29,
 * R570): everything of it but its times, its place and its moments. A general event states its title, its
 * text, its categories, who can come and the waiver; a class states none of them, since they are its
 * course's, and holds only its own arrangements. It is kept consistent with how a person comes and who it
 * is for by {@see settled()}.
 */
final readonly class EventFacts
{
    /**
     * @param  ?string  $title  A general event's name; null for a class.
     * @param  ?string  $description  A general event's plain text; null for a class.
     * @param  list<int>  $categoryKeys  A general event's categories' row keys, one to eight; none for a class.
     * @param  ?int  $courseKey  The row key of its course; null for a general event.
     * @param  ?WhoCanCome  $whoCanCome  Who can come to a general event; null for a class.
     * @param  ?bool  $waiverAsked  Whether a general event asks the liability waiver; null for a class.
     * @param  bool  $private  Whether it is a private use of an area.
     * @param  ?string  $note  A word for this one event; null for none.
     * @param  EventRegistration  $registration  How a person comes.
     * @param  ?int  $seats  How many people may attend; null for no limit.
     * @param  ?Money  $memberPrice  A member's price; null for none.
     * @param  ?Money  $nonmemberPrice  A nonmember's price; null for none.
     * @param  ?Money  $materialsFee  The materials fee; null for none.
     * @param  ?int  $lengthSeconds  How long a meeting lasts where its end is not given.
     * @param  ?int  $cancelHoursBefore  The hours before its first meeting until which a cancel gives back everything; null for the settings'.
     * @param  ?int  $refundPercentAfter  The share given back after that, in whole percent; null for the settings'.
     * @param  ?\DateTimeImmutable  $registrationClosesAt  When registration closes; null for when the first meeting starts.
     * @param  int  $guestLimit  How many guests one registration may bring, as set, 0 to 8: taken only while the event qualifies.
     */
    public function __construct(
        public ?string $title,
        public ?string $description,
        public array $categoryKeys,
        public ?int $courseKey,
        public ?WhoCanCome $whoCanCome,
        public ?bool $waiverAsked,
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
    ) {}

    /**
     * The facts made consistent (decision 15 of the plan): an event nobody registers for takes no payment,
     * so its prices are zero, it has no materials fee and no seat limit; an event a person signs up for
     * elsewhere states no price and no limit here; an event for members, or a private one, states no
     * nonmember's price; and a class states none of its course's facts.
     *
     * @param  string  $currency  The organization's currency, for a price of zero.
     * @param  EventAudience  $audience  Who it is for: a general event's own, or a class's course's.
     */
    public function settled(string $currency, EventAudience $audience): self
    {
        [$member, $nonmember, $materials, $seats] = match ($this->registration) {
            EventRegistration::None => [new Money(0, $currency), new Money(0, $currency), null, null],
            EventRegistration::Elsewhere => [null, null, null, null],
            EventRegistration::Here => [$this->memberPrice, $this->nonmemberPrice, $this->materialsFee, $this->seats],
        };
        if ($audience !== EventAudience::Everyone || $this->private) {
            $nonmember = null;
        }
        $class = $this->courseKey !== null;

        return new self(
            $class ? null : $this->title,
            $class ? null : $this->description,
            $class ? [] : array_values(array_unique($this->categoryKeys)),
            $this->courseKey,
            $class ? null : $this->whoCanCome,
            $class ? null : $this->waiverAsked,
            $this->private,
            $this->note,
            $this->registration,
            $seats,
            $member,
            $nonmember,
            $materials,
            $this->lengthSeconds,
            $this->cancelHoursBefore,
            $this->refundPercentAfter,
            $this->registrationClosesAt,
            $this->guestLimit,
        );
    }

    /**
     * The same facts with registration closing at another moment, as a repeat moved by some days has it.
     *
     * @param  ?\DateTimeImmutable  $closesAt  The moment; null for when the first meeting starts.
     */
    public function closingAt(?\DateTimeImmutable $closesAt): self
    {
        return new self($this->title, $this->description, $this->categoryKeys, $this->courseKey, $this->whoCanCome, $this->waiverAsked, $this->private, $this->note, $this->registration, $this->seats, $this->memberPrice, $this->nonmemberPrice, $this->materialsFee, $this->lengthSeconds, $this->cancelHoursBefore, $this->refundPercentAfter, $closesAt, $this->guestLimit);
    }
}
