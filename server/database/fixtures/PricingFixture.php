<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Enums\Ledger\InvoiceLineType;
use App\Models\People\Person;
use App\Models\Pricing\DiscountCode;
use App\Models\Pricing\Tax;
use App\Models\Pricing\TaxClass;
use App\Services\Memberships\MembershipDays;
use App\Services\Pricing\DiscountCodes;
use App\Services\Pricing\TaxTable;
use App\Support\Memberships\Money;
use App\Support\Pricing\NewDiscountCode;
use App\Support\Refusal;

/**
 * Tax classes, rates and discount codes for tests (docs/codingStandards.md, Tests), built through the
 * pricing part's services as an operation would build them, never by writing rows.
 *
 * Every class key and every code carries a random tail, so what one test makes never meets what another
 * made. The caller sets who is acting, and the organization's currency where a code takes an amount.
 */
final readonly class PricingFixture
{
    /** The advice every taxed class and every type put in one is given on. */
    public const string ADVICE = 'A sample accountant.';

    /**
     * @param  TaxTable  $table  The tax table.
     * @param  DiscountCodes  $codes  The codes.
     * @param  RandomSource  $random  The tail of every key and code.
     * @param  MembershipDays  $days  Today, in the organization's days.
     */
    public function __construct(
        private TaxTable $table,
        private DiscountCodes $codes,
        private RandomSource $random,
        private MembershipDays $days,
    ) {}

    /**
     * A tax class with its rates, each from today unless a day is given, and types of line put in it on a
     * sample accountant's advice. It is made untaxed, given its rates and then switched to taxed where it
     * is, as a treasurer does, so a taxed class is given at least one rate.
     *
     * @param  array<string, int>  $rates  The rate of each tax, in millionths, by the tax's name.
     * @param  list<InvoiceLineType>  $types  The types of line to put in it.
     * @param  bool  $taxed  Whether it is taxed.
     * @param  ?string  $startsOn  The first day of every rate, `Y-m-d`; null for today.
     */
    public function taxClass(array $rates = [], array $types = [], bool $taxed = true, ?string $startsOn = null): TaxClass
    {
        $key = 'sample'.bin2hex($this->random->bytes(4));
        $class = $this->accepted($this->table->setClass($key, 'Sample class', false, null));
        foreach ($rates as $name => $rate) {
            $this->accepted($this->table->addRate($class, $name, $rate, $startsOn ?? $this->days->today()));
        }
        if ($taxed) {
            $class = $this->accepted($this->table->setClass($key, 'Sample class', true, self::ADVICE));
        }
        foreach ($types as $type) {
            $this->accepted($this->table->putTypeInClass($type, $class, self::ADVICE));
        }

        return $class;
    }

    /**
     * A code that takes a share off, for anyone and with no limit unless given.
     *
     * @param  int  $shareOffMillionths  The share, in millionths.
     * @param  ?InvoiceLineType  $type  The type it applies to; null for any.
     * @param  ?int  $usesAllowed  Its uses in all.
     * @param  ?Person  $forPerson  The one person it is for.
     * @param  ?int  $usesPerPerson  Its uses for one person.
     */
    public function shareCode(int $shareOffMillionths = 250000, ?InvoiceLineType $type = null, ?int $usesAllowed = null, ?Person $forPerson = null, ?int $usesPerPerson = null): DiscountCode
    {
        return $this->accepted($this->codes->create(new NewDiscountCode(self::codeText($this->random), 'A sample discount', $type, null, $shareOffMillionths, $forPerson, $usesAllowed, $usesPerPerson)));
    }

    /**
     * A rate of a tax added to a class.
     *
     * @param  TaxClass  $class  The class.
     * @param  string  $name  The tax's name.
     * @param  int  $rateMillionths  The rate, in millionths.
     * @param  string  $startsOn  Its first day, `Y-m-d`: today or later.
     */
    public function taxClassRate(TaxClass $class, string $name, int $rateMillionths, string $startsOn): Tax
    {
        return $this->accepted($this->table->addRate($class, $name, $rateMillionths, $startsOn));
    }

    /**
     * A code for a quarter off whose days are given, such as days that are over.
     *
     * @param  string  $startsOn  Its first day, `Y-m-d`.
     * @param  string  $endsOn  Its last day, `Y-m-d`.
     */
    public function endedCode(string $startsOn, string $endsOn): DiscountCode
    {
        return $this->accepted($this->codes->create(new NewDiscountCode(self::codeText($this->random), 'A sample discount', null, null, 250000, startsOn: $startsOn, endsOn: $endsOn)));
    }

    /**
     * A code that takes an amount off, for anyone and with no limit.
     *
     * @param  Money  $amountOff  The amount.
     * @param  ?InvoiceLineType  $type  The type it applies to; null for any.
     */
    public function amountCode(Money $amountOff, ?InvoiceLineType $type = null): DiscountCode
    {
        return $this->accepted($this->codes->create(new NewDiscountCode(self::codeText($this->random), 'A sample amount off', $type, $amountOff, null)));
    }

    /**
     * A code's text that no other test uses.
     *
     * @param  RandomSource  $random  The source of its tail.
     */
    public static function codeText(RandomSource $random): string
    {
        return 'SAMPLE-'.strtoupper(bin2hex($random->bytes(5)));
    }

    /**
     * The value made, where a service accepted it.
     *
     * @template TValue of object
     *
     * @param  TValue|Refusal  $made  What the service answered.
     * @return TValue
     *
     * @throws \LogicException When it refused.
     */
    private function accepted(object $made): object
    {
        if ($made instanceof Refusal) {
            throw new \LogicException("The pricing fixture was refused: {$made->code->value}.");
        }

        return $made;
    }
}
