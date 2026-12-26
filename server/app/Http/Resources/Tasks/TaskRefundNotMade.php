<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Enums\Registrations\RefundNotMadeCause;
use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\PublicId;
use App\Support\Tasks\RefundNotMadeDetails;

/**
 * A refund for a canceled session that was not made, as the API gives it on a payment's task of the
 * treasurer's task list of payments with no member (EVT-8, QUE-2): the registrations the payment
 * paid for, what is still owed back of them, why it was not given back, and each invoice line it is owed
 * on with what is owed on it, which a refund from the task names so that no live registration's money goes back. The task is given only to a
 * caller who may see the payer's money.
 */
#[Example(['registrationIds' => ['Pm3xR7cV'], 'cause' => 'refundFailed'])]
final readonly class TaskRefundNotMade
{
    /**
     * @param  list<PublicId>  $registrationIds  The canceled registrations the payment paid for, whose money is owed back.
     * @param  Money  $owed  What is still owed back of them.
     * @param  RefundNotMadeCause  $cause  Why it was not given back: the refund failed at the payment company, the payment was made outside this site, or the payment company could not be asked.
     * @param  list<TaskRefundNotMadeLine>  $lines  Each invoice line of those registrations that money is owed on, with what is owed on it, in the order the payment paid them; they add up to `owed`. A refund from the task gives back each line's own amount, so no live registration's money goes back.
     */
    public function __construct(
        public array $registrationIds,
        public Money $owed,
        public RefundNotMadeCause $cause,
        public array $lines,
    ) {}

    /**
     * The answer for a refund not made.
     *
     * @param  RefundNotMadeDetails  $facts  What the task list found.
     */
    public static function of(RefundNotMadeDetails $facts): self
    {
        return new self($facts->registrationIds, Money::of($facts->owed), $facts->cause, array_map(TaskRefundNotMadeLine::of(...), $facts->lines));
    }
}
