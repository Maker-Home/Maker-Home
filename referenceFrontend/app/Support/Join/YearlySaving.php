<?php

declare(strict_types=1);

namespace App\Support\Join;

use App\ApiClient\Plan;
use App\ApiClient\PlanTerm;
use App\Support\Admin\MoneyAmount;

/**
 * What a yearly plan saves over twelve months of the monthly plan of the same cover, as the Become a member
 * page shows it (docs/design.md MEM-4): worked out from the plans as the API lists them, at each read, and
 * never stored. A yearly plan's partner is the one monthly plan in the list that covers the same number of
 * people, in the same currency; with none, or with more than one, there is no saving to show. The saving is
 * `1 - yearly / (12 * monthly)`, as a whole percent rounded to the nearest, and shown only above zero.
 */
final class YearlySaving
{
    /** The months a yearly plan's price is set against. */
    private const int MONTHS = 12;

    /**
     * The whole percent a yearly plan saves over its monthly partner; null where it is not yearly, has no
     * single partner, or saves nothing.
     *
     * @param  Plan  $plan  The plan the saving is worked out for.
     * @param  list<Plan>  $plans  The plans it is set against: those the public can buy.
     */
    public static function percent(Plan $plan, array $plans): ?int
    {
        if ($plan->term !== PlanTerm::Yearly) {
            return null;
        }
        $partners = array_values(array_filter($plans, static fn (Plan $other): bool => $other->term === PlanTerm::Monthly
            && $other->peopleCovered === $plan->peopleCovered
            && $other->price->currency === $plan->price->currency));
        $percent = count($partners) === 1 ? MoneyAmount::percentBelow($plan->price, $partners[0]->price, self::MONTHS) : null;

        return $percent !== null && $percent > 0 ? $percent : null;
    }

    /**
     * Whether any of the plans is yearly and saves over its monthly partner.
     *
     * @param  list<Plan>  $plans  The plans the public can buy.
     */
    public static function any(array $plans): bool
    {
        return array_any($plans, static fn (Plan $plan): bool => self::percent($plan, $plans) !== null);
    }
}
