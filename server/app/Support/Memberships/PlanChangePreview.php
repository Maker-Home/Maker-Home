<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Enums\Memberships\PlanChangeDirection;
use App\Enums\Memberships\PlanChangeRefundTo;
use App\Enums\Memberships\PlanChangeTimeframe;
use App\Models\Ledger\Payment;
use App\Models\Memberships\Plan;
use App\Models\People\Person;
use App\Support\Ledger\PricedLine;

/**
 * What a change of a membership's plan would do, written nowhere (docs/design.md PAY-39, PAY-41, D306): the
 * plan it moves from and to, which way it goes, and the two priced lines of the change made today. A move up
 * or the same takes effect today. A move down is offered both ways, for an admin to choose: at the end of the
 * paid term, with nothing given back, or today, with the lines' total given back, how much of it goes back to
 * the payment method that paid the present term and through which payment, the rest staying as credit. Then the
 * next renewal of the change made today and its price, and who pays. In a term a free month covers, any change
 * takes effect at the end of that term and charges and gives back nothing (PAY-73).
 */
final readonly class PlanChangePreview
{
    /**
     * @param  Plan  $from  The plan the membership is on today.
     * @param  Plan  $to  The plan it would move to.
     * @param  PlanChangeDirection  $direction  Up, down or the same.
     * @param  ?PlanChangeTimeframe  $timeframe  Now for a move up or the same; null for a move down, which an admin
     *                                           chooses; the end of the term for any change in a term a free month covers.
     * @param  string  $effectiveOn  The day the change takes effect, `Y-m-d`: today, or the end of the term a free month covers.
     * @param  non-empty-list<PricedLine>  $lines  The change made today: the credit for the old plan's days still to
     *                                             come and the charge for the new plan over the same days, or over a whole
     *                                             new term where the term length changes, in that order.
     * @param  ?string  $atTermEnd  For a move down, and for any change in a term a free month covers, the day after
     *                              the paid-through day, `Y-m-d`, when it takes effect if the member finishes the
     *                              paid term; null for any other.
     * @param  ?PlanChangeRefundTo  $refundTo  For a move down, where what a change made today gives back goes; null for any other.
     * @param  string  $renewalOn  The next billing day after the change made today, `Y-m-d`.
     * @param  Money  $renewalPrice  The new plan's price for one term, before tax.
     * @param  Person  $payer  Who pays for the membership.
     * @param  int  $refundAmount  For a move down, what of what a change made today gives back goes back to
     *                             the payment method that paid the present term, in minor units; the rest
     *                             stays as credit. Nothing for any other.
     * @param  ?Payment  $refundFrom  The payment it goes back through; null where nothing goes back.
     * @param  int  $creditApplied  What of the payer's credit comes off what the change made today charges, in
     *                              minor units (PAY-32); nothing where it charges nothing.
     */
    public function __construct(
        public Plan $from,
        public Plan $to,
        public PlanChangeDirection $direction,
        public ?PlanChangeTimeframe $timeframe,
        public string $effectiveOn,
        public array $lines,
        public ?string $atTermEnd,
        public ?PlanChangeRefundTo $refundTo,
        public string $renewalOn,
        public Money $renewalPrice,
        public Person $payer,
        public int $refundAmount = 0,
        public ?Payment $refundFrom = null,
        public int $creditApplied = 0,
    ) {}

    /**
     * The same preview with what of the payer's credit comes off what the change made today charges.
     *
     * @param  int  $credit  The credit, in minor units: no more than what it charges.
     *
     * @throws \LogicException For credit below nothing or above what it charges.
     */
    public function withCredit(int $credit): self
    {
        if ($credit < 0 || $credit > max(0, $this->dueNow())) {
            throw new \LogicException('The credit that comes off a change is no more than what it charges.');
        }

        return new self($this->from, $this->to, $this->direction, $this->timeframe, $this->effectiveOn, $this->lines, $this->atTermEnd, $this->refundTo, $this->renewalOn, $this->renewalPrice, $this->payer, $this->refundAmount, $this->refundFrom, $credit);
    }

    /**
     * What the saved method is charged for the change made today, in minor units: what it charges, less the
     * payer's credit that comes off; nothing for a move down.
     */
    public function amountDue(): int
    {
        return max(0, $this->dueNow()) - $this->creditApplied;
    }

    /**
     * What the change made today charges, with tax: the two lines added up; below nothing for a move down,
     * which gives that much back. Nothing for a change that waits for the end of a term a free month covers,
     * which charges and gives back nothing.
     */
    public function dueNow(): int
    {
        if ($this->timeframe === PlanChangeTimeframe::TermEnd) {
            return 0;
        }
        $due = 0;
        foreach ($this->lines as $line) {
            $due += $line->total()->amount;
        }

        return $due;
    }
}
