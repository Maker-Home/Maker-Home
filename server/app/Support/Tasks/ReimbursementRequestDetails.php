<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Enums\Reimbursements\ReimbursementRequestState;
use App\Support\Memberships\Money;
use App\Support\PublicId;

/**
 * What a task of the list Reimbursements is about (docs/design.md PAY-76, QUE-2, QUE-3): a request that waits, or
 * one approved paid out whose line is not paid yet, with the class it names, the amount and what it was for.
 * Computed when the task is read.
 */
final readonly class ReimbursementRequestDetails
{
    /**
     * @param  ?PublicId  $sessionId  The session's id; null for a request that names none.
     * @param  ?string  $sessionTitle  What the class is called; null for a request that names none.
     * @param  Money  $amount  What was asked, while it waits, or what was approved, once approved.
     * @param  string  $description  What it was for.
     * @param  ReimbursementRequestState  $state  Waiting, or approved and owed.
     */
    public function __construct(
        public ?PublicId $sessionId,
        public ?string $sessionTitle,
        public Money $amount,
        public string $description,
        public ReimbursementRequestState $state,
    ) {}
}
