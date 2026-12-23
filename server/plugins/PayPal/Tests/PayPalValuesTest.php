<?php

declare(strict_types=1);

namespace Plugins\PayPal\Tests;

use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use PaypalServerSdkLib\Models\CardBrand;
use PHPUnit\Framework\TestCase;
use Plugins\PayPal\PayPalTranslation;
use Plugins\PayPal\PayPalValues;

/**
 * The translations between the system's values and PayPal's (`docs/requirements/payments.md`, R162): an
 * amount in minor units as PayPal writes it, in the currencies PayPal takes in whole units though they
 * have two decimals, and the system's reference as PayPal keeps it.
 */
final class PayPalValuesTest extends TestCase
{
    /**
     * A card's brand is handed on in the usual spelling of its network and one not known as PayPal gave it.
     */
    public function test_a_card_s_brand_is_handed_on_in_the_usual_spelling_of_its_network_and_one_not_known_as_paypal_gave_it(): void
    {
        $spelled = array_map(static fn (string $brand): string => PayPalTranslation::cardBrand($brand), ['VISA', 'MASTERCARD', 'AMEX', 'DISCOVER', 'DINERS', 'JCB', 'CHINA_UNION_PAY', 'MAESTRO']);
        $saved = PayPalTranslation::savedCard('vtokbrandsample0001', ['brand' => 'AMEX', 'last_digits' => '0005', 'expiry' => '2030-07']);
        $unknown = PayPalTranslation::savedCard('vtokbrandsample0002', ['brand' => 'NEW_NETWORK', 'last_digits' => '0005']);

        $this->assertSame(['Visa', 'Mastercard', 'American Express', 'Discover', 'Diners Club', 'JCB', 'UnionPay', 'Maestro'], $spelled);
        $this->assertSame('American Express', $saved->brand);
        $this->assertSame('NEW_NETWORK', $unknown->brand, 'A brand the map does not know is passed on as PayPal gave it.');
        $this->assertSame(array_keys(PayPalTranslation::CARD_BRANDS), array_values(array_filter((new \ReflectionClass(CardBrand::class))->getConstants(), static fn (mixed $brand): bool => $brand !== CardBrand::UNKNOWN)), 'Every brand PayPal\'s reference lists for a card is mapped, but its unknown one, in the order of the reference.');
        foreach (PayPalTranslation::CARD_BRANDS as $brand => $name) {
            $this->assertSame($name, PayPalTranslation::savedCard('vtokbrandsample0003', ['brand' => $brand])->brand, 'Each name is one a saved method takes.');
        }
    }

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
            $this->assertSame(preg_replace('/[^0-9.]/', '', LedgerAmounts::words($money)), str_contains($written, '.') ? $written : $written.($currency === 'JPY' ? '' : '.00'), "{$currency}: what PayPal is sent is what the ledger reads in words.");
            $this->assertSame($minor, $read?->amount, $currency);
        }
    }

    /**
     * An amount is written and read with as many decimals as its currency has, never two assumed.
     */
    public function test_an_amount_is_written_and_read_with_as_many_decimals_as_its_currency_has(): void
    {
        foreach ([['KWD', 12345, '12.345'], ['KWD', 5, '0.005'], ['CLF', 10000, '1.0000'], ['CLP', 2500, '2500'], ['EUR', 7, '0.07']] as [$currency, $minor, $written]) {
            $this->assertSame(['currency_code' => $currency, 'value' => $written], PayPalValues::amount(new Money($minor, $currency)), $currency);
            $this->assertSame($minor, PayPalValues::decimal($written, $currency)?->amount, $currency);
        }
        $this->assertNull(PayPalValues::decimal('25.5', 'CLP'), 'A part of a unit of a currency with none is not an amount.');
        $this->assertNull(PayPalValues::decimal('1.2345', 'KWD'), 'More decimals than the currency has is not an amount.');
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
