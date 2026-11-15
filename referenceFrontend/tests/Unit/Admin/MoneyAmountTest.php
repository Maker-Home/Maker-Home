<?php

declare(strict_types=1);

namespace Tests\Unit\Admin;

use App\Support\Admin\MoneyAmount;
use PHPUnit\Framework\TestCase;

/**
 * Money shown and typed in whole units of its currency and sent in minor units (docs/design.md MEM-3).
 */
final class MoneyAmountTest extends TestCase
{
    public function test_an_amount_is_shown_in_whole_units_with_its_currencys_decimals(): void
    {
        $this->assertSame('25.00 USD', MoneyAmount::shown(2500, 'USD'));
        $this->assertSame('0.05 EUR', MoneyAmount::shown(5, 'EUR'));
        $this->assertSame('2500 JPY', MoneyAmount::shown(2500, 'JPY'));
        $this->assertSame('2.500 KWD', MoneyAmount::shown(2500, 'KWD'));
        $this->assertSame('-1.50', MoneyAmount::typed(-150, 'USD'));
    }

    public function test_an_amount_typed_in_whole_units_is_its_minor_units(): void
    {
        $this->assertSame(5000, MoneyAmount::minorUnits('50', 'USD'));
        $this->assertSame(5000, MoneyAmount::minorUnits('50.00', 'USD'));
        $this->assertSame(5050, MoneyAmount::minorUnits(' 50.5 ', 'USD'));
        $this->assertSame(2500, MoneyAmount::minorUnits('2500', 'JPY'));
        $this->assertSame(1001, MoneyAmount::minorUnits('1.001', 'BHD'));
        $this->assertSame(999999999999 * 100 + 99, MoneyAmount::minorUnits('999999999999.99', 'USD'));
    }

    public function test_text_that_is_not_an_amount_of_the_currency_is_none(): void
    {
        foreach (['', '25,00', '1.005', '-1', '1e3', 'twenty', '1234567890123'] as $typed) {
            $this->assertNull(MoneyAmount::minorUnits($typed, 'USD'), $typed);
        }
        $this->assertNull(MoneyAmount::minorUnits('25.5', 'JPY'));
    }

    public function test_an_amount_on_the_public_pages_is_its_sign_and_the_amount_with_no_cents_where_there_are_none(): void
    {
        $this->assertSame('$40', MoneyAmount::spoken(4000, 'USD'));
        $this->assertSame('$12.50', MoneyAmount::spoken(1250, 'USD'));
        $this->assertSame('$0.05', MoneyAmount::spoken(5, 'usd'));
        $this->assertSame('$1,000', MoneyAmount::spoken(100000, 'USD'));
        $this->assertSame('$1,234,567.89', MoneyAmount::spoken(123456789, 'USD'));
        $this->assertSame('€35', MoneyAmount::spoken(3500, 'EUR'));
        $this->assertSame('£7.25', MoneyAmount::spoken(725, 'GBP'));
        $this->assertSame('-$5', MoneyAmount::spoken(-500, 'USD'));
    }

    public function test_an_amount_of_a_currency_whose_sign_is_not_known_has_its_code_after_it(): void
    {
        $this->assertSame('40 CHF', MoneyAmount::spoken(4000, 'CHF'));
        $this->assertSame('12.50 CAD', MoneyAmount::spoken(1250, 'CAD'));
        $this->assertSame('2,500 JPY', MoneyAmount::spoken(2500, 'JPY'));
        $this->assertSame('2.500 KWD', MoneyAmount::spoken(2500, 'KWD'));
        $this->assertSame('3 KWD', MoneyAmount::spoken(3000, 'KWD'));
    }
}
