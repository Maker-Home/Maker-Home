<?php

declare(strict_types=1);

namespace App\Contracts\Pricing;

use App\Enums\Pricing\PriceDenialReason;
use App\Support\Ledger\LineTax;

/**
 * A tax rule's answer for one line (docs/design.md INT-10, PAY-68, PAY-69): the taxes it puts on the line,
 * none included, with the key of the tax class it priced the line in where it reads classes, or a denial
 * with its reason, a case of {@see PriceDenialReason} beside its words. A denial stops the charge: the rule
 * is never skipped.
 */
final readonly class TaxVerdict
{
    /**
     * @param  list<LineTax>  $taxes  The taxes on the line; empty for a denial.
     * @param  ?PriceDenialReason  $reason  Why the rule denies the price; null when it does not.
     * @param  ?string  $denial  The same in words, for the log and the developer; null when it does not.
     * @param  ?string  $classKey  The key of the tax class the line was priced in; null for a line in no
     *                             class, for a rule that reads no classes, and for a denial.
     */
    private function __construct(
        public array $taxes,
        public ?PriceDenialReason $reason,
        public ?string $denial,
        public ?string $classKey = null,
    ) {}

    /**
     * The rule taxes the line with these taxes.
     *
     * @param  list<LineTax>  $taxes  The taxes; empty where nothing is taxed.
     * @param  ?string  $classKey  The key of the tax class the line was priced in; null for none.
     */
    public static function taxed(array $taxes = [], ?string $classKey = null): self
    {
        return new self($taxes, null, null, $classKey);
    }

    /**
     * The rule denies the price.
     *
     * @param  PriceDenialReason  $reason  Why: any reason but a rule's failure, which only the rules'
     *                                     caller gives ({@see self::failed()}).
     * @param  string  $words  Why, in words for the log and the developer: never shown to a payer.
     *
     * @throws \InvalidArgumentException When the reason is a rule's failure.
     */
    public static function denied(PriceDenialReason $reason, string $words): self
    {
        if ($reason === PriceDenialReason::RuleFailed) {
            throw new \InvalidArgumentException('A rule denies for a reason of its own; that it failed is said by the caller of the rules.');
        }

        return new self([], $reason, $words);
    }

    /**
     * The rule failed, so the price is denied. Given only by the one caller of the rules, for a rule that
     * threw.
     *
     * @param  string  $words  What failed, in words for the log and the developer: the rule's name, never
     *                         what it threw.
     */
    public static function failed(string $words): self
    {
        return new self([], PriceDenialReason::RuleFailed, $words);
    }

    /**
     * Whether the rule denied the price.
     */
    public function isDenied(): bool
    {
        return $this->reason !== null;
    }
}
