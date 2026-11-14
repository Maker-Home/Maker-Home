<?php

declare(strict_types=1);

namespace App\Contracts\Pricing;

use App\Support\Ledger\LineTax;

/**
 * A tax rule's answer for one line (docs/design.md INT-10, PAY-68): the taxes it puts on the line, none
 * included, or a denial with its reason. A denial stops the charge: the rule is never skipped.
 */
final readonly class TaxVerdict
{
    /**
     * @param  list<LineTax>  $taxes  The taxes on the line; empty for a denial.
     * @param  ?string  $denial  Why the rule denies the price; null when it does not.
     */
    private function __construct(
        public array $taxes,
        public ?string $denial,
    ) {}

    /**
     * The rule taxes the line with these taxes.
     *
     * @param  list<LineTax>  $taxes  The taxes; empty where nothing is taxed.
     */
    public static function taxed(array $taxes = []): self
    {
        return new self($taxes, null);
    }

    /**
     * The rule denies the price.
     *
     * @param  string  $reason  Why, for the log and the developer: never shown to a payer.
     */
    public static function denied(string $reason): self
    {
        return new self([], $reason);
    }

    /**
     * Whether the rule denied the price.
     */
    public function isDenied(): bool
    {
        return $this->denial !== null;
    }
}
