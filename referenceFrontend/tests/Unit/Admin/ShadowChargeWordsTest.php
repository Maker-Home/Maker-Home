<?php

declare(strict_types=1);

namespace Tests\Unit\Admin;

use App\ApiClient\Money;
use App\ApiClient\PersonSummary;
use App\ApiClient\ShadowCharge;
use App\ApiClient\ShadowChargeCharged;
use App\ApiClient\ShadowChargeDifference;
use App\Http\Controllers\Admin\BillingSwitch\ShadowChargeFilters;
use App\Http\Controllers\Admin\BillingSwitch\ShadowChargeWords;
use PHPUnit\Framework\TestCase;

/**
 * What the Shadow billing page says of each difference and of a row with none, and what its filters ask
 * of listShadowCharges (App\Http\Controllers\Admin\BillingSwitch).
 */
final class ShadowChargeWordsTest extends TestCase
{
    public function test_each_difference_has_its_words_and_an_unknown_one_is_read_as_its_key(): void
    {
        $this->assertSame(
            ['Amount differs', 'Tax differs', 'Charged on another day', 'Not charged at the source', 'Not expected here'],
            array_map(ShadowChargeWords::difference(...), ShadowChargeDifference::cases()),
        );
        $this->assertSame('Late fee', ShadowChargeWords::difference('lateFee'));
    }

    public function test_a_side_that_charged_alone_is_red_and_two_that_differ_are_yellow(): void
    {
        $this->assertSame('badge bg-danger-lt', ShadowChargeWords::badge(ShadowChargeDifference::NotCharged));
        $this->assertSame('badge bg-danger-lt', ShadowChargeWords::badge(ShadowChargeDifference::NotExpected));
        $this->assertSame('badge bg-warning-lt', ShadowChargeWords::badge(ShadowChargeDifference::Amount));
        $this->assertSame('badge bg-warning-lt', ShadowChargeWords::badge('lateFee'));
    }

    public function test_a_row_with_no_difference_matches_where_the_source_charged_and_has_none_yet_where_it_has_not(): void
    {
        $money = new Money(5000, 'USD');
        $charged = new ShadowChargeCharged('invoice', '2030-01-15', $money, new Money(0, 'USD'), $money, $money);
        $payer = new PersonSummary('payer', 'Sample Payer');

        $this->assertSame('Matches', ShadowChargeWords::noDifference(new ShadowCharge('row', '2030-01-15', $payer, 'membership', null, $charged, [])));
        $this->assertSame('None yet', ShadowChargeWords::noDifference(new ShadowCharge('row', '2030-01-15', $payer, 'membership', null, null, [])));
    }

    public function test_the_filters_read_the_days_and_one_difference_and_drop_what_the_list_does_not_take(): void
    {
        $filters = ShadowChargeFilters::fromQuery(['from' => '2030-01-01', 'until' => '2030-01-31', 'difference' => 'tax', 'cursor' => 'next']);

        $this->assertSame('tax', $filters->differences());
        $this->assertSame(['from' => '2030-01-01', 'until' => '2030-01-31', 'difference' => 'tax'], $filters->query());
        $this->assertSame(3, $filters->active());
        $this->assertSame('next', $filters->cursor);

        $dropped = ShadowChargeFilters::fromQuery(['from' => 'today', 'until' => '2030-02-30', 'difference' => 'everything', 'cursor' => ['x']]);
        $this->assertSame([], $dropped->query());
        $this->assertNull($dropped->differences());
        $this->assertSame(0, $dropped->active());
        $this->assertNull($dropped->cursor);
    }

    public function test_any_difference_asks_for_every_difference(): void
    {
        $filters = ShadowChargeFilters::fromQuery(['difference' => ShadowChargeFilters::ANY]);

        $this->assertSame('amount,tax,day,notCharged,notExpected', $filters->differences());
        $this->assertSame(['difference' => 'any'], $filters->query());
    }
}
