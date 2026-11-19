<?php

declare(strict_types=1);

namespace App\Support\Queues;

use App\Enums\Registrations\RefundNotMadeCause;
use App\Support\Memberships\Money;
use App\Support\PublicId;

/**
 * What an item of the treasurer's queue of payments with no member holds for a payment whose refund for a
 * canceled event was not made (docs/design.md EVT-8, QUE-2): the registrations it paid for, what is still
 * owed back of them, and why it was not given back. Computed when the item is read.
 */
final readonly class RefundNotMadeFacts
{
    /**
     * @param  list<PublicId>  $registrationIds  The canceled registrations the payment paid for, whose money is owed back.
     * @param  Money  $owed  What is still owed back of them.
     * @param  RefundNotMadeCause  $cause  Why it was not given back.
     * @param  list<PublicId>  $lineIds  The invoice lines of those registrations that the money is owed on.
     */
    public function __construct(
        public array $registrationIds,
        public Money $owed,
        public RefundNotMadeCause $cause,
        public array $lineIds,
    ) {}
}
