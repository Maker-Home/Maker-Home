<?php

declare(strict_types=1);

namespace App\Contracts\Pricing;

use App\Support\Ledger\PriceAdjustment;

/**
 * A price rule's answer for one line (docs/design.md INT-10): the adjustments it makes, none included, or a
 * denial with its reason. A denial stops the charge: the rule is never skipped.
 */
final readonly class PriceVerdict
{
    /**
     * @param  list<PriceAdjustment>  $adjustments  What the rule changes; empty for a denial.
     * @param  ?string  $denial  Why the rule denies the price; null when it does not.
     */
    private function __construct(
        public array $adjustments,
        public ?string $denial,
    ) {}

    /**
     * The rule prices the line, with these adjustments.
     *
     * @param  list<PriceAdjustment>  $adjustments  What it changes; empty where it changes nothing.
     */
    public static function priced(array $adjustments = []): self
    {
        return new self($adjustments, null);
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
