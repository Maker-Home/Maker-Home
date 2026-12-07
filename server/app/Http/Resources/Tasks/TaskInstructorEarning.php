<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Enums\InstructorPay\InstructorEarningStatus;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Contract\References;
use App\Support\Tasks\InstructorEarningFacts;

/**
 * What a line of earnings is, as the API gives it on a task of the list of instructor pay
 * (docs/design.md INS-5, INS-6): its class, its amount and its status.
 */
final readonly class TaskInstructorEarning
{
    /**
     * @param  Reference  $event  The class's id.
     * @param  Money  $amount  The line's amount, with its sign.
     * @param  InstructorEarningStatus  $status  `waiting` for approval, or `approved` and not paid yet.
     */
    public function __construct(
        #[References('event')] public Reference $event,
        public Money $amount,
        public InstructorEarningStatus $status,
    ) {}

    /**
     * The answer for what a line is.
     *
     * @param  InstructorEarningFacts  $facts  What the task list found.
     */
    public static function of(InstructorEarningFacts $facts): self
    {
        return new self(Reference::byId($facts->eventId, $facts->eventTitle), Money::of($facts->amount), $facts->status);
    }
}
