<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\MembershipPlanChange;
use App\ApiClient\MembershipPlanChangePreview;
use App\ApiClient\Money;
use App\ApiClient\PlanChangeDirection;
use App\ApiClient\PlanChangeRefundTo;
use App\ApiClient\PlanChangeState;
use App\Support\Admin\MembershipWords;
use App\Support\Payments\AmountShown;

/**
 * The sentences of a change of plan (docs/design.md MEM-7, PAY-39, PAY-41), for the member's pages and the
 * admin's, read from what the API answers: what is charged today; for an admin's move down, its two ways; the
 * next renewal; and a change that waits or has been made.
 */
final class PlanChangeWords
{
    /** The field of a review's Confirm that carries back what the change charges, as the preview gave it ({@see AmountShown}). */
    public const string SHOWN = 'shownTotal';

    /**
     * What a review's Confirm carries back as the amount the change charges: the preview's total where it
     * is above nothing, and nothing otherwise, which a move down always sends, as the API asks.
     *
     * @param  MembershipPlanChangePreview  $preview  The preview.
     */
    public static function shownTotal(MembershipPlanChangePreview $preview): string
    {
        $total = $preview->price->total;

        return AmountShown::field($total->amount > 0 ? $total : new Money(0, $total->currency));
    }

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
     * The way of a move down that takes effect today, with what goes back to the payment method that paid the
     * term and what stays as the payer's credit, both as the preview answers them (PAY-41).
     *
     * @param  MembershipPlanChangePreview  $preview  The preview, of a move down.
     */
    public static function now(MembershipPlanChangePreview $preview): string
    {
        $back = $preview->now;
        if ($back === null || $back->amount->amount <= 0) {
            return 'Now, with no refund';
        }
        if (! self::refunds($preview)) {
            return 'Now, with '.MembershipWords::money($back->amount).' left as the payer\'s credit';
        }
        $refund = 'Now, with a refund of '.MembershipWords::money($back->refundAmount).' to the payment method that paid';
        $credit = $back->amount->amount - $back->refundAmount->amount;

        return $credit > 0 ? $refund.' and '.MembershipWords::money(new Money($credit, $back->amount->currency)).' left as the payer\'s credit' : $refund;
    }

    /**
     * Whether a move down made today refunds anything to the payment method that paid the term.
     *
     * @param  MembershipPlanChangePreview  $preview  The preview, of a move down.
     */
    public static function refunds(MembershipPlanChangePreview $preview): bool
    {
        return $preview->now !== null && $preview->now->refundTo === PlanChangeRefundTo::PaymentMethod && $preview->now->refundAmount->amount > 0;
    }

    /**
     * The sentence under the two ways of a move down: what happens to a refund that fails, or that the term's
     * payment cannot be refunded to a payment method; null where a move made today gives nothing back.
     *
     * @param  MembershipPlanChangePreview  $preview  The preview, of a move down.
     */
    public static function nowNote(MembershipPlanChangePreview $preview): ?string
    {
        if (self::refunds($preview)) {
            return 'If the refund fails, the amount stays as the payer\'s credit.';
        }
        if ($preview->now === null || $preview->now->amount->amount <= 0) {
            return null;
        }

        return 'The payment for this term cannot be refunded to a payment method. You can pay the credit out with Pay out credit.';
    }

    /**
     * What a move down made today says once it is made with a refund, on the refund's own page.
     *
     * @param  MembershipPlanChange  $change  The change, as the API answered it.
     */
    public static function refunding(MembershipPlanChange $change): string
    {
        return 'The plan changed to '.$change->toPlan->name.' today. The payment company is refunding the difference, and this page says when it has.';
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
