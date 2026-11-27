<?php

declare(strict_types=1);

namespace App\Support\Memberships;

use App\Support\Money\Rounding;

/**
 * An amount of money: a whole count of minor units of one currency (docs/codingStandards.md, API, and
 * Database and data). Arithmetic on money is this class's: each operation answers a new amount, refuses two
 * currencies and a result too large for an integer as a caller's mistake, and uses only whole numbers, so no
 * float ever touches money. A division states its rounding ({@see Rounding}).
 */
final readonly class Money
{
    /**
     * The largest amount an operation takes, in minor units: small enough that the product of two amounts
     * fits an integer.
     */
    public const int LARGEST = 100_000_000;

    /**
     * @param  int  $amount  The count of minor units: 2500 is 25.00 in a currency of two decimals.
     * @param  string  $currency  The ISO 4217 code, three capital letters.
     */
    public function __construct(
        public int $amount,
        public string $currency,
    ) {}

    /**
     * This amount and another added.
     *
     * @param  Money  $other  The amount added, of the same currency.
     *
     * @throws \InvalidArgumentException When the currencies differ or the sum is too large for an integer.
     */
    public function plus(Money $other): self
    {
        $this->sameCurrency($other);
        if (($other->amount > 0 && $this->amount > PHP_INT_MAX - $other->amount) || ($other->amount < 0 && $this->amount < PHP_INT_MIN - $other->amount)) {
            throw new \InvalidArgumentException('A sum of money is too large for an integer.');
        }

        return new self($this->amount + $other->amount, $this->currency);
    }

    /**
     * This amount less another.
     *
     * @param  Money  $other  The amount taken away, of the same currency.
     *
     * @throws \InvalidArgumentException When the currencies differ or the difference is too large for an integer.
     */
    public function minus(Money $other): self
    {
        $this->sameCurrency($other);
        if (($other->amount < 0 && $this->amount > PHP_INT_MAX + $other->amount) || ($other->amount > 0 && $this->amount < PHP_INT_MIN + $other->amount)) {
            throw new \InvalidArgumentException('A difference of money is too large for an integer.');
        }

        return new self($this->amount - $other->amount, $this->currency);
    }

    /**
     * This amount on the other side of nothing: a credit for a charge, or the reverse.
     *
     * @throws \InvalidArgumentException When the amount is the one integer with no opposite.
     */
    public function negated(): self
    {
        if ($this->amount === PHP_INT_MIN) {
            throw new \InvalidArgumentException('An amount of money is too large for an integer once negated.');
        }

        return new self(-$this->amount, $this->currency);
    }

    /**
     * This amount times a whole number: a price for several.
     *
     * @param  int  $times  How many times, a whole number of either sign.
     *
     * @throws \InvalidArgumentException When the product is too large for an integer.
     */
    public function multipliedBy(int $times): self
    {
        return new self(self::product($this->amount, $times), $this->currency);
    }

    /**
     * Whether this amount is less than, the same as or more than another of the same currency.
     *
     * @param  Money  $other  The amount compared with.
     * @return int -1 when this is less, 0 when the same, 1 when more.
     *
     * @throws \InvalidArgumentException When the currencies differ.
     */
    public function compareTo(Money $other): int
    {
        $this->sameCurrency($other);

        return $this->amount <=> $other->amount;
    }

    /**
     * Whether this amount is nothing.
     */
    public function isZero(): bool
    {
        return $this->amount === 0;
    }

    /**
     * A fraction of this amount, the amount times the numerator over the denominator, rounded once to a
     * whole minor unit the way stated: a rate, a share or part of a term.
     *
     * @param  int  $numerator  The fraction's numerator, of either sign.
     * @param  int  $denominator  The fraction's denominator, above nothing.
     * @param  Rounding  $rounding  How the result is rounded.
     *
     * @throws \InvalidArgumentException When the denominator is nothing or less, or the amount times the
     *                                   numerator is too large for an integer.
     */
    public function fraction(int $numerator, int $denominator, Rounding $rounding): self
    {
        return new self($rounding->divide(self::product($this->amount, $numerator), $denominator), $this->currency);
    }

    /**
     * Refuse an amount of another currency.
     *
     * @param  Money  $other  The other amount.
     *
     * @throws \InvalidArgumentException When its currency is not this one's.
     */
    private function sameCurrency(Money $other): void
    {
        if ($other->currency !== $this->currency) {
            throw new \InvalidArgumentException("Money is worked in one currency, and {$other->currency} is not {$this->currency}.");
        }
    }

    /**
     * Two whole numbers multiplied, refused where the product does not fit an integer.
     *
     * @param  int  $first  One factor.
     * @param  int  $second  The other.
     *
     * @throws \InvalidArgumentException When the product is too large.
     */
    private static function product(int $first, int $second): int
    {
        if ($first === 0 || $second === 0) {
            return 0;
        }
        // Each bound is divided by a factor, so the test itself never overflows.
        $tooLarge = $first > 0
            ? ($second > 0 ? $first > intdiv(PHP_INT_MAX, $second) : $second < intdiv(PHP_INT_MIN, $first))
            : ($second > 0 ? $first < intdiv(PHP_INT_MIN, $second) : $second < intdiv(PHP_INT_MAX, $first));
        if ($tooLarge) {
            throw new \InvalidArgumentException('A product of money is too large for an integer.');
        }

        return $first * $second;
    }
}
