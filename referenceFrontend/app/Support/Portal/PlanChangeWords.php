<?php

declare(strict_types=1);

namespace App\Support\Portal;

use App\ApiClient\MembershipPlanChange;
use App\ApiClient\MembershipPlanChangePreview;
use App\ApiClient\PlanChangeState;
use App\ApiClient\PlanChangeTimeframe;
use App\Support\Admin\MembershipWords;

/**
 * The sentences of a change of plan (docs/design.md MEM-7, PAY-39), for the member's pages and the admin's, read
 * from what the API answers: what is charged today, or the day the plan changes with nothing charged; the next
 * renewal; and a change that waits or has been made.
 */
final class PlanChangeWords
{
    /**
     * What the change charges today, or when it takes effect where it charges nothing.
     *
     * @param  MembershipPlanChangePreview  $preview  The preview.
     * @param  bool  $own  Whether the member reads it about their own plan, or an admin about another's.
     */
    public static function dueNow(MembershipPlanChangePreview $preview, bool $own = true): string
    {
        if ($preview->takesEffect === PlanChangeTimeframe::Now && $preview->price !== null) {
            return ($own ? 'You pay ' : 'The payer is charged ').MembershipWords::money($preview->price->total).' today.';
        }

        return ($own ? 'Your plan' : 'The plan').' changes on '.MembershipWords::day($preview->effectiveOn).'. Nothing is charged today.';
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
     * A change that waits: scheduled for the next billing day, or pending its payment.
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
