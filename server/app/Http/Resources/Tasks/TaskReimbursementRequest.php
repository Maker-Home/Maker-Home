<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Enums\Reimbursements\ReimbursementRequestState;
use App\Http\Resources\Memberships\Money;
use App\Http\Resources\Reference;
use App\Support\Contract\Example;
use App\Support\Contract\References;
use App\Support\Tasks\ReimbursementRequestDetails;

/**
 * What a reimbursement request is, as the API gives it on a task of the list Reimbursements (PAY-76,
 * QUE-3): one that waits, or one approved paid out and owed, with its session where it names one, the
 * amount and what it was for.
 */
#[Example(['description' => 'A shared locker in the wood shop.', 'state' => 'waiting'])]
final readonly class TaskReimbursementRequest
{
    /**
     * @param  ?Reference  $session  The session it names; null for none.
     * @param  Money  $amount  What was asked, while it waits, or what was approved, once approved.
     * @param  string  $description  What it was for, as the person typed it.
     * @param  ReimbursementRequestState  $state  `waiting`, or `approved` for one paid out whose line is owed.
     */
    public function __construct(
        #[References('session')] public ?Reference $session,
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
        return new self($facts->sessionId === null ? null : Reference::byId($facts->sessionId, $facts->sessionTitle ?? ''), Money::of($facts->amount), $facts->description, $facts->state);
    }
}
