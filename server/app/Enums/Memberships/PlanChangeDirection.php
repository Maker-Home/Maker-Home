<?php

declare(strict_types=1);

namespace App\Enums\Memberships;

use App\Support\Billing\ProratedChange;

/**
 * Which way a change of a membership's plan goes (docs/design.md MEM-7, PAY-40, PAY-41, D306): up costs
 * more, down gives money back, and the same moves no money. A member makes a move up or the same for their
 * own membership; a move down is made by an admin alone.
 */
enum PlanChangeDirection: string
{
    /** It costs more: a dearer plan of the same term length, or monthly to yearly. It takes effect at once and the difference is charged then. */
    case Up = 'up';

    /** It gives money back: a cheaper plan of the same term length, or yearly to monthly. An admin chooses whether it takes effect at the end of the paid term or now. */
    case Down = 'down';

    /** A plan of the same price and term length: it takes effect at once and moves no money. */
    case Same = 'same';

    /**
     * The one answer to which way a change goes, worked out from its proration: the sign of the
     * difference, and where that is nothing, the term lengths, monthly to yearly being up and yearly to
     * monthly down. The preview and the change both ask it.
     *
     * @param  ProratedChange  $change  The change, prorated for today.
     * @param  PlanTerm  $from  The term length of the plan it moves from.
     * @param  PlanTerm  $to  The term length of the plan it moves to.
     */
    public static function of(ProratedChange $change, PlanTerm $from, PlanTerm $to): self
    {
        return match (true) {
            $change->difference->amount > 0 => self::Up,
            $change->difference->amount < 0 => self::Down,
            $from === $to => self::Same,
            $to === PlanTerm::Yearly => self::Up,
            default => self::Down,
        };
    }
}
