<?php

declare(strict_types=1);

namespace App\Support\Events;

/**
 * An event's terms for registering and canceling (docs/design.md EVT-3, EVT-7; proposal N3 of the plan):
 * the moment registration closes, the moment until which a person cancels for a full refund, and the
 * cancellation fee after that, until the event starts: the share of what was paid that is kept.
 */
final readonly class RegistrationTerms
{
    /**
     * @param  ?\DateTimeImmutable  $closesAt  When registration closes; null for an event with no meeting yet.
     * @param  ?\DateTimeImmutable  $fullRefundUntil  Until when, inclusive, a cancel gives back everything; null for an event with no meeting yet.
     * @param  ?\DateTimeImmutable  $startsAt  When its first meeting starts, after which a person cancels no more; null for none.
     * @param  int  $cancelHoursBefore  How many hours before the first meeting the full refund ends.
     * @param  int  $cancellationFeePercent  The cancellation fee after that: the share of what was paid that is kept, in whole percent from 0 to 100.
     * @param  bool  $byTheOrganization  Whether they give back everything because the organization moved the event after the seat was taken, or canceled it (EVT-8), so nothing of a materials fee is kept (EVT-7).
     * @param  int  $closesHoursBefore  How many hours before the first meeting registration closes, from which $closesAt is worked out.
     *
     * @throws \InvalidArgumentException When either hours are below none or the fee is outside 0 to 100 percent.
     */
    public function __construct(
        public ?\DateTimeImmutable $closesAt,
        public ?\DateTimeImmutable $fullRefundUntil,
        public ?\DateTimeImmutable $startsAt,
        public int $cancelHoursBefore,
        public int $cancellationFeePercent,
        public bool $byTheOrganization = false,
        public int $closesHoursBefore = 0,
    ) {
        if ($closesHoursBefore < 0 || $cancelHoursBefore < 0 || $cancellationFeePercent < 0 || $cancellationFeePercent > 100) {
            throw new \InvalidArgumentException('A cancel deadline is no hours or more, and its cancellation fee is 0 to 100 percent.');
        }
    }

    /**
     * The same terms giving back everything to a cancel at any moment: the deadline is the start, and the
     * cancellation fee after it is none. They hold for a registration of an event that was canceled.
     */
    public function givingEverything(): self
    {
        return new self($this->closesAt, $this->startsAt, $this->startsAt, $this->cancelHoursBefore, 0, true, $this->closesHoursBefore);
    }

    /**
     * Whether a cancel gives back everything until the first meeting starts, as a person is told after a
     * move: false for an event with no meeting yet.
     */
    public function everythingUntilStart(): bool
    {
        if ($this->startsAt === null) {
            return false;
        }

        return $this->cancellationFeePercent === 0 || ($this->fullRefundUntil !== null && $this->fullRefundUntil >= $this->startsAt);
    }

    /**
     * Whether a person may cancel their own registration at a moment: until the first meeting starts,
     * and at any moment for an event with no meeting yet. An admin cancels at any time.
     *
     * @param  \DateTimeImmutable  $at  The moment of the cancel.
     */
    public function personMayCancelAt(\DateTimeImmutable $at): bool
    {
        return $this->startsAt === null || $at < $this->startsAt;
    }

    /**
     * The share of what was paid a cancel at a moment gives back, in whole percent: all of it until the
     * deadline, and all less the cancellation fee after it.
     *
     * @param  \DateTimeImmutable  $at  The moment of the cancel.
     */
    public function refundPercentAt(\DateTimeImmutable $at): int
    {
        return $this->fullRefundUntil === null || $at <= $this->fullRefundUntil ? 100 : 100 - $this->cancellationFeePercent;
    }
}
