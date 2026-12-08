<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Contract\References;
use App\Support\Tasks\ReimbursementRequestFacts;

/**
 * What a reimbursement request that waits is, as the API gives it on a task of the list of instructor pay
 * (docs/design.md INS-10): its class, the amount asked and what it was for.
 */
final readonly class TaskReimbursementRequest
{
    /**
     * @param  Reference  $event  The class it is for.
     * @param  Money  $amount  What was asked.
     * @param  string  $description  What it was for, as the instructor typed it.
     */
    public function __construct(
        #[References('event')] public Reference $event,
        public Money $amount,
        public string $description,
    ) {}

    /**
     * The answer for what a request is.
     *
     * @param  ReimbursementRequestFacts  $facts  What the task list found.
     */
    public static function of(ReimbursementRequestFacts $facts): self
    {
        return new self(Reference::byId($facts->eventId, $facts->eventTitle), Money::of($facts->amount), $facts->description);
    }
}
