<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Enums\Registrations\RefundNotMadeCause;
use App\Http\Resources\Memberships\Money;
use App\Support\PublicId;
use App\Support\Queues\RefundNotMadeFacts;

/**
 * A refund for a canceled event that was not made, as the API gives it on a payment's item of the
 * treasurer's queue of payments with no member (docs/design.md EVT-8, QUE-2): the registrations the payment
 * paid for, what is still owed back of them, why it was not given back, and the invoice lines it is owed
 * on, which a refund from the item names so that no live registration's money goes back. The item is given only to a
 * caller who may see the payer's money.
 */
final readonly class QueueItemRefundNotMade
{
    /**
     * @param  list<PublicId>  $registrationIds  The canceled registrations the payment paid for, whose money is owed back.
     * @param  Money  $owed  What is still owed back of them.
     * @param  RefundNotMadeCause  $cause  Why it was not given back: the refund failed at the payment company, the payment was made outside this site, or the payment company could not be asked.
     * @param  list<PublicId>  $lineIds  The invoice lines of those registrations that the money is owed on, each with something left to refund; a refund from the item names these lines.
     */
    public function __construct(
        public array $registrationIds,
        public Money $owed,
        public RefundNotMadeCause $cause,
        public array $lineIds,
    ) {}

    /**
     * The answer for a refund not made.
     *
     * @param  RefundNotMadeFacts  $facts  What the queue found.
     */
    public static function of(RefundNotMadeFacts $facts): self
    {
        return new self($facts->registrationIds, Money::of($facts->owed), $facts->cause, $facts->lineIds);
    }
}
