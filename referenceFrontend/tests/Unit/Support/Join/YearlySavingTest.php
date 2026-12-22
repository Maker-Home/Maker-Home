<?php

declare(strict_types=1);

namespace Tests\Unit\Support\Join;

use App\ApiClient\Money;
use App\ApiClient\Plan;
use App\ApiClient\PlanTerm;
use App\Support\Join\YearlySaving;
use PHPUnit\Framework\TestCase;

/**
 * What a yearly plan saves over twelve months of the one monthly plan of the same cover, rounded to a whole percent.
 */
final class YearlySavingTest extends TestCase
{
    public function test_the_saving_is_rounded_to_the_nearest_whole_percent_and_shown_only_above_zero(): void
    {
        $monthly = self::plan('m1', PlanTerm::Monthly, 5000, 1);
        $cases = [
            50000 => 17,
            57000 => 5,
            57250 => 5,
            57350 => 4,
            59800 => null,
            60000 => null,
            66000 => null,
        ];
        foreach ($cases as $yearly => $percent) {
            $plan = self::plan('y1', PlanTerm::Yearly, $yearly, 1);
            $this->assertSame($percent, YearlySaving::percent($plan, [$monthly, $plan]), (string) $yearly);
        }
        $this->assertNull(YearlySaving::percent($monthly, [$monthly]), 'A monthly plan shows no saving.');
    }

    public function test_a_yearly_plan_with_no_monthly_plan_of_its_cover_shows_no_saving(): void
    {
        $yearly = self::plan('y3', PlanTerm::Yearly, 75000, 3);
        $plans = [self::plan('m1', PlanTerm::Monthly, 5000, 1), $yearly];

        $this->assertNull(YearlySaving::percent($yearly, $plans));
        $this->assertFalse(YearlySaving::any($plans));
    }

    public function test_a_yearly_plan_with_two_monthly_plans_of_its_cover_shows_no_saving(): void
    {
        $yearly = self::plan('y1', PlanTerm::Yearly, 50000, 1);
        $plans = [self::plan('m1', PlanTerm::Monthly, 5000, 1), self::plan('m2', PlanTerm::Monthly, 4000, 1), $yearly];

        $this->assertNull(YearlySaving::percent($yearly, $plans));
        $this->assertTrue(YearlySaving::any([$plans[0], $yearly]));
    }

    /**
     * A plan the public can buy, at a price in dollars' cents.
     *
     * @param  string  $id  Its id.
     * @param  PlanTerm  $term  Its term.
     * @param  int  $cents  Its price for one term, in minor units.
     * @param  int  $people  How many people it covers.
     */
    private static function plan(string $id, PlanTerm $term, int $cents, int $people): Plan
    {
        $moment = new \DateTimeImmutable('@0');

        return new Plan($id, '"re5755f23dc0b7fbebcd059d34cbd1d8a"', 'Plan '.$id, new Money($cents, 'USD'), $term, $people, 0, false, true, null, $moment, $moment, [], [], null);
    }
}
