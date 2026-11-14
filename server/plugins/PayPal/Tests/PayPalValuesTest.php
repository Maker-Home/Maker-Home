<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use PHPUnit\Framework\TestCase;
use Plugins\PayPal\PayPalValues;

/**
 * The translations between the system's values and PayPal's (docs/design.md section 8.2, R162): an
 * amount in minor units as PayPal writes it, in the currencies PayPal takes in whole units though they
 * have two decimals, and the system's reference as PayPal keeps it.
 */
final class PayPalValuesTest extends TestCase
{
    /**
     * A currency paypal takes in whole units is sent and read in the units the ledger counts.
     */
    public function test_a_currency_paypal_takes_in_whole_units_is_sent_and_read_in_the_units_the_ledger_counts(): void
    {
        foreach ([['HUF', 500000, '5000'], ['TWD', 123400, '1234'], ['JPY', 5000, '5000'], ['USD', 2500, '25.00']] as [$currency, $minor, $written]) {
            $money = new Money($minor, $currency);

            $sent = PayPalValues::amount($money);
            $read = PayPalValues::decimal($written, $currency);

            $this->assertSame(['currency_code' => $currency, 'value' => $written], $sent, $currency);
            $this->assertSame(str_replace(',', '', explode(' ', LedgerAmounts::words($money))[0]), str_contains($written, '.') ? $written : $written.($currency === 'JPY' ? '' : '.00'), "{$currency}: what PayPal is sent is what the ledger reads in words.");
            $this->assertSame($minor, $read?->amount, $currency);
        }
    }

    /**
     * An amount of forint or new taiwan dollars with a part of a unit cannot be sent.
     */
    public function test_an_amount_of_forint_or_new_taiwan_dollars_with_a_part_of_a_unit_cannot_be_sent(): void
    {
        $this->assertNull(PayPalValues::amount(new Money(500050, 'HUF')));
        $this->assertNull(PayPalValues::amount(new Money(99, 'TWD')));
        $this->assertNull(PayPalValues::decimal('5000.50', 'HUF'));
        $this->assertSame(500000, PayPalValues::decimal('5000.00', 'HUF')?->amount);
    }

    /**
     * A reference paypal can keep is kept as itself and a longer one as its digest.
     */
    public function test_a_reference_paypal_can_keep_is_kept_as_itself_and_a_longer_one_as_its_digest(): void
    {
        $short = 'chk:'.str_repeat('a', 123);
        $long = 'chk:'.str_repeat('a', 124);

        $this->assertSame('chk,'.str_repeat('a', 123), PayPalValues::customId($short));
        $this->assertSame($short, PayPalValues::reference(PayPalValues::customId($short)));
        $this->assertLessThanOrEqual(127, strlen(PayPalValues::customId($long)));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_.,-]+$/', PayPalValues::customId($long), 'A refund\'s custom_id takes letters, digits and -_., alone.');
        $this->assertNotSame(PayPalValues::customId($long), PayPalValues::customId($long.'b'));
        $this->assertNull(PayPalValues::reference(PayPalValues::customId($long)), 'A digest is never read back as the system\'s own reference.');
    }
}
