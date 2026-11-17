<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\MembershipPlanChange;
use App\ApiClient\MembershipPlanChangePreview;
use App\ApiClient\PlanChangeDirection;
use App\ApiClient\PlanChangeRefundTo;
use App\ApiClient\PlanChangeState;
use App\Support\Admin\MembershipWords;

/**
 * The sentences of a change of plan (docs/design.md MEM-7, PAY-39, PAY-41), for the member's pages and the
 * admin's, read from what the API answers: what is charged today; for an admin's move down, its two ways; the
 * next renewal; and a change that waits or has been made.
 */
final class PlanChangeWords
{
    /**
     * Whether the preview is of a move down, which an admin alone makes, choosing how it takes effect.
     *
     * @param  MembershipPlanChangePreview  $preview  The preview.
     */
    public static function isDown(MembershipPlanChangePreview $preview): bool
    {
        return $preview->direction === PlanChangeDirection::Down;
    }

    /**
     * What a change made at once charges today, or that it charges nothing.
     *
     * @param  MembershipPlanChangePreview  $preview  The preview.
     * @param  bool  $own  Whether the member reads it about their own plan, or an admin about another's.
     */
    public static function dueNow(MembershipPlanChangePreview $preview, bool $own = true): string
    {
        if ($preview->price->total->amount > 0) {
            return ($own ? 'You pay ' : 'The payer is charged ').MembershipWords::money($preview->price->total).' today.';
        }

        return ($own ? 'Your plan' : 'The plan').' changes today. Nothing is charged.';
    }

    /**
     * The way of a move down that lets the member finish the term they paid for.
     *
     * @param  MembershipPlanChangePreview  $preview  The preview, of a move down.
     */
    public static function atTermEnd(MembershipPlanChangePreview $preview): string
    {
        return 'At the end of the paid term ('.MembershipWords::day($preview->atTermEnd).'), no refund';
    }

    /**
     * The way of a move down that takes effect today, with what it gives back and where.
     *
     * @param  MembershipPlanChangePreview  $preview  The preview, of a move down.
     */
    public static function now(MembershipPlanChangePreview $preview): string
    {
        $back = $preview->now;
        if ($back === null || $back->amount->amount <= 0) {
            return 'Now, with no refund';
        }
        $amount = MembershipWords::money($back->amount);

        return $back->refundTo === PlanChangeRefundTo::PaymentMethod ? "Now, with a refund of {$amount} to the card" : "Now, with {$amount} left as credit on the account";
    }

    /**
     * The next renewal and its price.
     *
     * @param  MembershipPlanChangePreview  $preview  The preview.
     */
    public static function renewal(MembershipPlanChangePreview $preview): string
    {
        return 'The next renewal is on '.MembershipWords::day($preview->renewalOn).', at '.MembershipWords::money($preview->renewalPrice).' before tax.';
    }

    /**
     * A change that waits: scheduled for the end of the paid term, or pending its payment.
     *
     * @param  MembershipPlanChange  $change  The change.
     * @param  bool  $own  Whether the member reads it about their own plan.
     */
    public static function waiting(MembershipPlanChange $change, bool $own = true): string
    {
        if ($change->state === PlanChangeState::Pending) {
            return 'The payment for the change to '.$change->toPlan->name.' is being processed.';
        }

        return ($own ? 'Your plan' : 'The plan').' changes to '.$change->toPlan->name.' on '.MembershipWords::day($change->effectiveOn).'.';
    }

    /**
     * What was done, once the change is made: scheduled, or applied.
     *
     * @param  MembershipPlanChange  $change  The change, as the API answered it.
     * @param  bool  $own  Whether the member reads it about their own plan.
     */
    public static function done(MembershipPlanChange $change, bool $own = true): string
    {
        if ($change->state === PlanChangeState::Applied) {
            return ($own ? 'Your plan' : 'The plan').' is now '.$change->toPlan->name.'.';
        }

        return self::waiting($change, $own).($change->state === PlanChangeState::Scheduled ? ' Nothing is charged today.' : '');
    }
}
