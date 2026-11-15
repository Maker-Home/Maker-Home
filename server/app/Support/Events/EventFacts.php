<?php

declare(strict_types=1);

namespace App\Support\Events;

use App\Enums\Events\EventAudience;
use App\Enums\Events\EventRegistration;
use App\Support\EventGround\AgeLines;
use App\Support\Memberships\Money;

/**
 * An event's own facts, whole, as they are written (docs/design.md EVT-1, EVT-5, EVT-12, EVT-28, EVT-29):
 * everything of it but its times, its place and its moments. It is kept consistent with how a person comes
 * and who it is for by {@see settled()}.
 */
final readonly class EventFacts
{
    /**
     * @param  string  $title  What it is called.
     * @param  string  $description  Plain text.
     * @param  list<int>  $categoryKeys  The row keys of its categories, one to eight.
     * @param  ?int  $courseKey  The row key of its course; null for a general event.
     * @param  EventAudience  $audience  Who it is for.
     * @param  EventRegistration  $registration  How a person comes.
     * @param  ?int  $seats  How many people may attend; null for no limit.
     * @param  ?Money  $memberPrice  A member's price; null for none.
     * @param  ?Money  $nonmemberPrice  A nonmember's price; null for none.
     * @param  ?Money  $materialsFee  The materials fee; null for none.
     * @param  ?int  $lengthSeconds  How long a meeting lasts where its end is not given.
     * @param  bool  $waiverAsked  Whether it asks the liability waiver.
     * @param  AgeLines  $ageLines  Its line for each age band that has one.
     * @param  ?int  $cancelHoursBefore  The hours before its first meeting until which a cancel gives back everything; null for the settings'.
     * @param  ?int  $refundPercentAfter  The share given back after that, in whole percent; null for the settings'.
     * @param  ?\DateTimeImmutable  $registrationClosesAt  When registration closes; null for when the first meeting starts.
     */
    public function __construct(
        public string $title,
        public string $description,
        public array $categoryKeys,
        public ?int $courseKey,
        public EventAudience $audience,
        public EventRegistration $registration,
        public ?int $seats,
        public ?Money $memberPrice,
        public ?Money $nonmemberPrice,
        public ?Money $materialsFee,
        public ?int $lengthSeconds,
        public bool $waiverAsked,
        public AgeLines $ageLines,
        public ?int $cancelHoursBefore = null,
        public ?int $refundPercentAfter = null,
        public ?\DateTimeImmutable $registrationClosesAt = null,
    ) {}

    /**
     * The facts made consistent (decision 15 of the plan): an event nobody registers for takes no payment,
     * so its prices are zero, it has no materials fee and no seat limit; an event a person signs up for
     * elsewhere states no price and no limit here; and an event for members, or a private one, states no
     * nonmember's price.
     *
     * @param  string  $currency  The organization's currency, for a price of zero.
     */
    public function settled(string $currency): self
    {
        [$member, $nonmember, $materials, $seats] = match ($this->registration) {
            EventRegistration::None => [new Money(0, $currency), new Money(0, $currency), null, null],
            EventRegistration::Elsewhere => [null, null, null, null],
            EventRegistration::Here => [$this->memberPrice, $this->nonmemberPrice, $this->materialsFee, $this->seats],
        };
        if ($this->audience !== EventAudience::Everyone) {
            $nonmember = null;
        }

        return new self($this->title, $this->description, array_values(array_unique($this->categoryKeys)), $this->courseKey, $this->audience, $this->registration, $seats, $member, $nonmember, $materials, $this->lengthSeconds, $this->waiverAsked, $this->ageLines, $this->cancelHoursBefore, $this->refundPercentAfter, $this->registrationClosesAt);
    }

    /**
     * The same facts with registration closing at another moment, as a repeat moved by some days has it.
     *
     * @param  ?\DateTimeImmutable  $closesAt  The moment; null for when the first meeting starts.
     */
    public function closingAt(?\DateTimeImmutable $closesAt): self
    {
        return new self($this->title, $this->description, $this->categoryKeys, $this->courseKey, $this->audience, $this->registration, $this->seats, $this->memberPrice, $this->nonmemberPrice, $this->materialsFee, $this->lengthSeconds, $this->waiverAsked, $this->ageLines, $this->cancelHoursBefore, $this->refundPercentAfter, $closesAt);
    }
}
