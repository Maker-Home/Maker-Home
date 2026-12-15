<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Enums\InstructorPay\PersonEarningStatus;
use App\Support\Memberships\Money;
use App\Support\PublicId;

/**
 * What a task of the list of instructor pay is about (docs/design.md INS-5, INS-6, QUE-2): the class the
 * line of earnings is for, its amount and its status. Computed when the task is read.
 */
final readonly class PersonEarningDetails
{
    /**
     * @param  PublicId  $sessionId  The session's id.
     * @param  string  $sessionTitle  What the class is called.
     * @param  Money  $amount  The line's amount, with its sign.
     * @param  PersonEarningStatus  $status  `waiting` for approval, or `approved` and not paid yet.
     */
    public function __construct(
        public PublicId $sessionId,
        public string $sessionTitle,
        public Money $amount,
        public PersonEarningStatus $status,
    ) {}
}
