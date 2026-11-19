<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Enums\InstructorPay\InstructorEarningStatus;
use App\Http\Resources\Memberships\Money;
use App\Support\PublicId;
use App\Support\Queues\InstructorEarningFacts;

/**
 * What a line of earnings is, as the API gives it on an item of the queue of instructor pay
 * (docs/design.md INS-5, INS-6, INS-7): its class, its amount, its status, and whether its instructor's
 * question on it waits for an answer.
 */
final readonly class QueueItemInstructorEarning
{
    /**
     * @param  PublicId  $eventId  The class's id.
     * @param  string  $eventTitle  What the class is called.
     * @param  Money  $amount  The line's amount, with its sign.
     * @param  InstructorEarningStatus  $status  `waiting` for approval, `approved` and not paid yet, or `paid` for a line in the queue only for its question.
     * @param  bool  $questioned  Whether a question of its instructor's on it waits for the treasurer's answer.
     */
    public function __construct(
        public PublicId $eventId,
        public string $eventTitle,
        public Money $amount,
        public InstructorEarningStatus $status,
        public bool $questioned,
    ) {}

    /**
     * The answer for what a line is.
     *
     * @param  InstructorEarningFacts  $facts  What the queue found.
     */
    public static function of(InstructorEarningFacts $facts): self
    {
        return new self($facts->eventId, $facts->eventTitle, Money::of($facts->amount), $facts->status, $facts->questioned);
    }
}
