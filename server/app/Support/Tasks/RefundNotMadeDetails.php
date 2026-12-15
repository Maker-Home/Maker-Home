<?php

declare(strict_types=1);

namespace App\Support\Tasks;

use App\Enums\Registrations\RefundNotMadeCause;
use App\Support\Memberships\Money;
use App\Support\PublicId;

/**
 * What a task of the treasurer's task list of payments with no member holds for a payment whose refund for a
 * canceled session was not made (docs/design.md EVT-8, QUE-2): the registrations it paid for, what is still
 * owed back of them, why it was not given back, and what is owed on each of their lines. Computed when the task is read.
 */
final readonly class RefundNotMadeDetails
{
    /**
     * @param  list<PublicId>  $registrationIds  The canceled registrations the payment paid for, whose money is owed back.
     * @param  Money  $owed  What is still owed back of them.
     * @param  RefundNotMadeCause  $cause  Why it was not given back.
     * @param  list<array{lineId: PublicId, owed: Money}>  $lines  Each invoice line of those registrations that money is owed on, with what is owed on it, in the order the payment paid them; they add up to `owed`.
     */
    public function __construct(
        public array $registrationIds,
        public Money $owed,
        public RefundNotMadeCause $cause,
        public array $lines,
    ) {}
}
