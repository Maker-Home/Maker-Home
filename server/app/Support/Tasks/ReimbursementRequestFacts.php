<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Support\Memberships\Money;
use App\Support\PublicId;

/**
 * What a task of the list of instructor pay is about where it is a reimbursement request that waits
 * (docs/design.md INS-10, QUE-2): the class it is for, the amount asked and what it was for. Computed when the
 * task is read.
 */
final readonly class ReimbursementRequestFacts
{
    /**
     * @param  PublicId  $eventId  The class's id.
     * @param  string  $eventTitle  What the class is called.
     * @param  Money  $amount  What was asked.
     * @param  string  $description  What it was for.
     */
    public function __construct(
        public PublicId $eventId,
        public string $eventTitle,
        public Money $amount,
        public string $description,
    ) {}
}
