<?php

declare(strict_types=1);

namespace Tests\Unit\Money;

use App\Support\Memberships\Money;
use App\Support\Money\Currencies;
use App\Support\Money\Rounding;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Arithmetic on money (docs/codingStandards.md, Database and data): sums, differences, an opposite, a
 * product and a comparison in one currency, each refusing two currencies and a result too large for an
 * integer; a fraction rounded one of three ways, the same on either side of nothing where it should be; and
 * the decimals of a currency's minor unit as ISO 4217 gives them.
 */
final class MoneyTest extends TestCase
{
    /** The currency of every amount here. */
    private const string CURRENCY = 'USD';

    public function test_sums_differences_and_opposites_stay_in_their_currency(): void
    {
        $this->assertEquals($this->money(1250), $this->money(1000)->plus($this->money(250)));
        $this->assertEquals($this->money(-250), $this->money(1000)->minus($this->money(1250)));
        $this->assertEquals($this->money(-1000), $this->money(1000)->negated());
        $this->assertEquals($this->money(3000), $this->money(1000)->multipliedBy(3));
        $this->assertEquals($this->money(-3000), $this->money(1000)->multipliedBy(-3));
        $this->assertSame(-1, $this->money(999)->compareTo($this->money(1000)));
        $this->assertSame(0, $this->money(1000)->compareTo($this->money(1000)));
        $this->assertSame(1, $this->money(1001)->compareTo($this->money(1000)));
        $this->assertTrue($this->money(0)->isZero());
        $this->assertFalse($this->money(-1)->isZero());
    }

    /**
     * Each operation that takes a second amount, given one of another currency.
     *
     * @return array<string, array{\Closure(Money, Money): mixed}>
     */
    public static function twoCurrencies(): array
    {
        return [
            'plus' => [static fn (Money $one, Money $other): Money => $one->plus($other)],
            'minus' => [static fn (Money $one, Money $other): Money => $one->minus($other)],
            'compareTo' => [static fn (Money $one, Money $other): int => $one->compareTo($other)],
        ];
    }

    /**
     * @param  \Closure(Money, Money): mixed  $operation  The operation.
     */
    #[DataProvider('twoCurrencies')]
    public function test_two_currencies_are_refused(\Closure $operation): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $operation(new Money(100, 'USD'), new Money(100, 'EUR'));
    }

    /**
     * Each operation given a result one past what an integer holds.
     *
     * @return array<string, array{\Closure(): Money}>
     */
    public static function tooLarge(): array
    {
        return [
            'a sum above the largest' => [static fn (): Money => (new Money(PHP_INT_MAX, 'USD'))->plus(new Money(1, 'USD'))],
            'a sum below the smallest' => [static fn (): Money => (new Money(PHP_INT_MIN, 'USD'))->plus(new Money(-1, 'USD'))],
            'a difference above the largest' => [static fn (): Money => (new Money(PHP_INT_MAX, 'USD'))->minus(new Money(-1, 'USD'))],
            'a difference below the smallest' => [static fn (): Money => (new Money(PHP_INT_MIN, 'USD'))->minus(new Money(1, 'USD'))],
            'the smallest negated' => [static fn (): Money => (new Money(PHP_INT_MIN, 'USD'))->negated()],
            'a product above the largest' => [static fn (): Money => (new Money(intdiv(PHP_INT_MAX, 2) + 1, 'USD'))->multipliedBy(2)],
            'a product below the smallest' => [static fn (): Money => (new Money(intdiv(PHP_INT_MIN, 3) - 1, 'USD'))->multipliedBy(3)],
            'two negatives multiplied past the largest' => [static fn (): Money => (new Money(-1, 'USD'))->multipliedBy(PHP_INT_MIN)],
            'a fraction whose product is too large' => [static fn (): Money => (new Money(PHP_INT_MAX, 'USD'))->fraction(2, 3, Rounding::HalfUp)],
        ];
    }

    /**
     * @param  \Closure(): Money  $operation  The operation.
     */
    #[DataProvider('tooLarge')]
    public function test_a_result_too_large_for_an_integer_is_refused(\Closure $operation): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $operation();
    }

    public function test_results_at_the_ends_of_an_integer_are_given(): void
    {
        $this->assertSame(PHP_INT_MAX, (new Money(PHP_INT_MAX - 1, 'USD'))->plus(new Money(1, 'USD'))->amount);
        $this->assertSame(PHP_INT_MIN, (new Money(PHP_INT_MIN + 1, 'USD'))->minus(new Money(1, 'USD'))->amount);
        $this->assertSame(PHP_INT_MIN, (new Money(intdiv(PHP_INT_MIN, 2), 'USD'))->multipliedBy(2)->amount);
        $this->assertSame(PHP_INT_MIN + 1, (new Money(PHP_INT_MAX, 'USD'))->multipliedBy(-1)->amount);
        $this->assertSame(Money::LARGEST * Money::LARGEST, (new Money(Money::LARGEST, 'USD'))->multipliedBy(Money::LARGEST)->amount);
    }

    /**
     * Amounts, a fraction of each, and what each way of rounding gives.
     *
     * @return array<string, array{int, int, int, int, int, int}>
     */
    public static function fractions(): array
    {
        return [
            'exact' => [1000, 1, 4, 250, 250, 250],
            'below a half' => [10, 1, 3, 3, 3, 4],
            'a half' => [5, 1, 2, 3, 2, 3],
            'above a half' => [20, 1, 3, 7, 6, 7],
            'a credit, below a half' => [-10, 1, 3, -3, -4, -3],
            'a credit, a half, away from nothing' => [-5, 1, 2, -3, -3, -2],
            'a credit, above a half' => [-20, 1, 3, -7, -7, -6],
            'a negative numerator' => [5, -1, 2, -3, -3, -2],
            'nothing' => [0, 7, 9, 0, 0, 0],
            'the whole' => [12345, 9, 9, 12345, 12345, 12345],
            'the largest denominator, exact' => [1, PHP_INT_MAX, PHP_INT_MAX, 1, 1, 1],
            'just under a half of the largest' => [1, intdiv(PHP_INT_MAX, 2), PHP_INT_MAX, 0, 0, 1],
            'just over a half of the largest' => [1, intdiv(PHP_INT_MAX, 2) + 1, PHP_INT_MAX, 1, 0, 1],
        ];
    }

    #[DataProvider('fractions')]
    public function test_a_fraction_is_rounded_the_way_stated(int $amount, int $numerator, int $denominator, int $halfUp, int $floor, int $ceiling): void
    {
        $money = $this->money($amount);

        $this->assertSame($halfUp, $money->fraction($numerator, $denominator, Rounding::HalfUp)->amount);
        $this->assertSame($floor, $money->fraction($numerator, $denominator, Rounding::Floor)->amount);
        $this->assertSame($ceiling, $money->fraction($numerator, $denominator, Rounding::Ceiling)->amount);
        $this->assertSame(self::CURRENCY, $money->fraction($numerator, $denominator, Rounding::HalfUp)->currency);
    }

    public function test_a_fraction_over_nothing_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->money(100)->fraction(1, 0, Rounding::Floor);
    }

    public function test_a_fraction_over_less_than_nothing_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);

        $this->money(100)->fraction(1, -2, Rounding::Ceiling);
    }

    public function test_a_currency_has_the_decimals_iso_4217_gives_it(): void
    {
        $this->assertSame(2, Currencies::decimals('USD'));
        $this->assertSame(2, Currencies::decimals('EUR'));
        $this->assertSame(0, Currencies::decimals('JPY'));
        $this->assertSame(3, Currencies::decimals('KWD'));
        $this->assertSame(4, Currencies::decimals('CLF'));
        $this->assertSame(4, Currencies::decimals('UYW'));
        $this->assertSame(0, Currencies::decimals('XXX'));
    }

    /**
     * An amount in the currency of every amount here.
     *
     * @param  int  $amount  The minor units.
     */
    private function money(int $amount): Money
    {
        return new Money($amount, self::CURRENCY);
    }
}
