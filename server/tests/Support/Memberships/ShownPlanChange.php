<?php

declare(strict_types=1);

namespace Tests\Support\Memberships;

use App\Enums\Memberships\PlanChangeTimeframe;
use App\Models\Memberships\Membership;
use App\Models\Memberships\Plan;
use App\Services\Memberships\MembershipPlanChanges;
use App\Support\Memberships\Money;
use App\Support\Memberships\PlanChangePreview;

/**
 * What a change of plan sends as `expectedTotal`, as a client gets it from the preview: what is due, the
 * preview's total above nothing less the payer's credit, and an amount of 0 for a move down, a change that
 * charges nothing, or one the preview refuses.
 */
final class ShownPlanChange
{
    /**
     * The amount shown for a change.
     *
     * @param  MembershipPlanChanges  $changes  The preview.
     * @param  Membership  $membership  The membership.
     * @param  Plan  $to  The plan it moves to.
     * @param  ?PlanChangeTimeframe  $takesEffect  How a move down takes effect; null for any other change.
     */
    public static function of(MembershipPlanChanges $changes, Membership $membership, Plan $to, ?PlanChangeTimeframe $takesEffect): Money
    {
        $preview = $takesEffect === null ? $changes->preview($membership, $to, true, true) : null;
        $due = $preview instanceof PlanChangePreview ? $preview->amountDue() : 0;

        return new Money($due, $to->price_currency);
    }

    /**
     * A change's body as a client sends it, with `expectedTotal` as the preview gives it now.
     *
     * @param  MembershipPlanChanges  $changes  The preview.
     * @param  Membership  $membership  The membership.
     * @param  array<string, mixed>  $body  The plan, and how and when it takes effect.
     * @return array<string, mixed>
     */
    public static function body(MembershipPlanChanges $changes, Membership $membership, array $body): array
    {
        $plan = is_string($body['planId'] ?? null) ? (new Plan)->newQuery()->where('public_id', $body['planId'])->first() : null;
        $way = is_string($body['takesEffect'] ?? null) ? PlanChangeTimeframe::tryFrom($body['takesEffect']) : null;
        $takesEffect = isset($body['takesEffect']) ? ($way ?? PlanChangeTimeframe::Now) : null;
        $shown = $plan instanceof Plan ? self::of($changes, $membership, $plan, $takesEffect) : new Money(0, 'USD');

        return [...$body, 'expectedTotal' => ['amount' => $shown->amount, 'currency' => $shown->currency]];
    }
}
