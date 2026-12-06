<?php

declare(strict_types=1);

namespace Tests\Unit\Admin;

use App\ApiClient\Money;
use App\ApiClient\PersonReference;
use App\ApiClient\ShadowCharge;
use App\ApiClient\ShadowChargeCharged;
use App\ApiClient\ShadowChargeDifference;
use App\Enums\Tone;
use App\Http\Controllers\Admin\BillingSwitch\ShadowChargeWords;
use PHPUnit\Framework\TestCase;

/**
 * What the Shadow billing page says of each difference and of a row with none
 * (App\Http\Controllers\Admin\BillingSwitch).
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
        $this->assertSame(Tone::Danger, ShadowChargeWords::tone(ShadowChargeDifference::NotCharged));
        $this->assertSame(Tone::Danger, ShadowChargeWords::tone(ShadowChargeDifference::NotExpected));
        $this->assertSame(Tone::Warning, ShadowChargeWords::tone(ShadowChargeDifference::Amount));
        $this->assertSame(Tone::Warning, ShadowChargeWords::tone('lateFee'));
    }

    public function test_a_row_with_no_difference_matches_where_the_source_charged_and_has_none_yet_where_it_has_not(): void
    {
        $money = new Money(5000, 'USD');
        $charged = new ShadowChargeCharged('invoice', '2030-01-15', $money, new Money(0, 'USD'), $money, $money);
        $payer = new PersonReference('payer', '"r2dfc9061060874e957332d86a551fa57"', 'Sample Payer', null);

        $this->assertSame('Matches', ShadowChargeWords::noDifference(new ShadowCharge('row', '"r40e3671cfeba03a73f8f1af9d9c04948"', '2030-01-15', $payer, 'membership', null, $charged, [])));
        $this->assertSame('None yet', ShadowChargeWords::noDifference(new ShadowCharge('row', '"r40e3671cfeba03a73f8f1af9d9c04948"', '2030-01-15', $payer, 'membership', null, null, [])));
    }
}
