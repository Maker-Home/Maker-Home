<?php

declare(strict_types=1);

namespace App\Support\Sessions;

/**
 * A session's terms for registering and canceling (docs/design.md EVT-3, EVT-7; proposal N3 of the plan):
 * the moment registration closes, the moment until which a person cancels for a full refund, and the
 * cancellation fee after that, until the session starts: the share of what was paid that is kept.
 */
final readonly class RegistrationTerms
{
    /**
     * @param  \DateTimeImmutable  $closesAt  When registration closes.
     * @param  \DateTimeImmutable  $fullRefundUntil  Until when, inclusive, a cancel gives back everything.
     * @param  \DateTimeImmutable  $startsAt  When the session starts, after which a person cancels no more.
     * @param  int  $cancelHoursBefore  How many hours before the session starts the full refund ends.
     * @param  int  $cancellationFeePercent  The cancellation fee after that: the share of what was paid that is kept, in whole percent from 0 to 100.
     * @param  bool  $byTheOrganization  Whether they give back everything because the organization moved the session after the seat was taken, or canceled it (EVT-8), so nothing of a materials fee is kept (EVT-7).
     * @param  int  $closesHoursBefore  How many hours before the session starts registration closes, from which $closesAt is worked out.
     *
     * @throws \InvalidArgumentException When either hours are below none or the fee is outside 0 to 100 percent.
     */
    public function __construct(
        public \DateTimeImmutable $closesAt,
        public \DateTimeImmutable $fullRefundUntil,
        public \DateTimeImmutable $startsAt,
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
     * cancellation fee after it is none. They hold for a registration of a session that was canceled.
     */
    public function givingEverything(): self
    {
        return new self($this->closesAt, $this->startsAt, $this->startsAt, $this->cancelHoursBefore, 0, true, $this->closesHoursBefore);
    }

    /**
     * Whether a cancel gives back everything until the session starts, as a person is told after a move.
     */
    public function everythingUntilStart(): bool
    {
        return $this->cancellationFeePercent === 0 || $this->fullRefundUntil >= $this->startsAt;
    }

    /**
     * Whether a person may cancel their own registration at a moment: until the session starts. An admin
     * cancels at any time.
     *
     * @param  \DateTimeImmutable  $at  The moment of the cancel.
     */
    public function personMayCancelAt(\DateTimeImmutable $at): bool
    {
        return $at < $this->startsAt;
    }

    /**
     * The share of what was paid a cancel at a moment gives back, in whole percent: all of it until the
     * deadline, and all less the cancellation fee after it.
     *
     * @param  \DateTimeImmutable  $at  The moment of the cancel.
     */
    public function refundPercentAt(\DateTimeImmutable $at): int
    {
        return $at <= $this->fullRefundUntil ? 100 : 100 - $this->cancellationFeePercent;
    }
}
