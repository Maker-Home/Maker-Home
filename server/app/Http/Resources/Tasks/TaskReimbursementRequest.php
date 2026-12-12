<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Enums\Reimbursements\ReimbursementRequestState;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Contract\References;
use App\Support\Tasks\ReimbursementRequestDetails;

/**
 * What a reimbursement request is, as the API gives it on a task of the list Reimbursements (docs/design.md
 * PAY-76, QUE-3): one that waits, or one approved paid out and owed, with its class where it names one, the
 * amount and what it was for.
 */
final readonly class TaskReimbursementRequest
{
    /**
     * @param  ?Reference  $event  The class it names; null for none.
     * @param  Money  $amount  What was asked, while it waits, or what was approved, once approved.
     * @param  string  $description  What it was for, as the person typed it.
     * @param  ReimbursementRequestState  $state  `waiting`, or `approved` for one paid out whose line is owed.
     */
    public function __construct(
        #[References('event')] public ?Reference $event,
        public Money $amount,
        public string $description,
        public ReimbursementRequestState $state,
    ) {}

    /**
     * The answer for what a request is.
     *
     * @param  ReimbursementRequestDetails  $facts  What the task list found.
     */
    public static function of(ReimbursementRequestDetails $facts): self
    {
        return new self($facts->eventId === null ? null : Reference::byId($facts->eventId, $facts->eventTitle ?? ''), Money::of($facts->amount), $facts->description, $facts->state);
    }
}
