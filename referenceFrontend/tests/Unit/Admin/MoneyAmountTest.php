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
}
