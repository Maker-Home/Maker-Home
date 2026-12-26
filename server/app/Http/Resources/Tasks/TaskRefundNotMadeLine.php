<?php

declare(strict_types=1);

namespace App\Http\Resources\Tasks;

use App\Http\Resources\Memberships\Money;
use App\Support\Contract\Example;
use App\Support\Memberships\Money as Amount;
use App\Support\PublicId;

/**
 * One invoice line of a refund for a canceled session that was not made, as the API gives it on a payment's
 * task of the treasurer's task list (EVT-8, QUE-2): the line, and what is owed back on it, which
 * a refund from the task gives back of that line.
 */
#[Example(['lineId' => 'Ug3wK7bN'])]
final readonly class TaskRefundNotMadeLine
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
