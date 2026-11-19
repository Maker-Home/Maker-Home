<?php

declare(strict_types=1);

namespace App\Http\Resources\Queues;

use App\Http\Resources\Memberships\Money;
use App\Support\Memberships\Money as Amount;
use App\Support\PublicId;

/**
 * One invoice line of a refund for a canceled event that was not made, as the API gives it on a payment's
 * item of the treasurer's queue (docs/design.md EVT-8, QUE-2): the line, and what is owed back on it, which
 * a refund from the item gives back of that line.
 */
final readonly class QueueItemRefundNotMadeLine
{
    /**
     * @param  PublicId  $lineId  The invoice line.
     * @param  Money  $owed  What is still owed back on it, tax included: what is left of it to refund.
     */
    public function __construct(
        public PublicId $lineId,
        public Money $owed,
    ) {}

    /**
     * The answer for one line.
     *
     * @param  array{lineId: PublicId, owed: Amount}  $line  The line and what is owed on it.
     */
    public static function of(array $line): self
    {
        return new self($line['lineId'], Money::of($line['owed']));
    }
}
