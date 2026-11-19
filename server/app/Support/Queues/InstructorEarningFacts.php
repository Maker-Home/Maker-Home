<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Enums\InstructorPay\InstructorEarningStatus;
use App\Support\Memberships\Money;
use App\Support\PublicId;

/**
 * What an item of the queue of instructor pay is about (docs/design.md INS-5, INS-6, INS-7, QUE-2): the
 * class the line of earnings is for, its amount, its status, and whether its instructor's question on it
 * waits for an answer. Computed when the item is read.
 */
final readonly class InstructorEarningFacts
{
    /**
     * @param  PublicId  $eventId  The class's id.
     * @param  string  $eventTitle  What the class is called.
     * @param  Money  $amount  The line's amount, with its sign.
     * @param  InstructorEarningStatus  $status  `waiting`, `approved`, or `paid` for a line in the queue only for its question.
     * @param  bool  $questioned  Whether a question of its instructor's on it waits for an answer.
     */
    public function __construct(
        public PublicId $eventId,
        public string $eventTitle,
        public Money $amount,
        public InstructorEarningStatus $status,
        public bool $questioned,
    ) {}
}
