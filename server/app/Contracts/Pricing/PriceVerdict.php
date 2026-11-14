<?php

declare(strict_types=1);

namespace App\Contracts\Pricing;

use App\Enums\Pricing\PriceDenialReason;
use App\Support\Ledger\PriceAdjustment;

/**
 * A price rule's answer for one line (docs/design.md INT-10): the adjustments it makes, none included, or a
 * denial with its reason, a case of {@see PriceDenialReason} beside its words. A denial stops the charge:
 * the rule is never skipped.
 */
final readonly class PriceVerdict
{
    /**
     * @param  list<PriceAdjustment>  $adjustments  What the rule changes; empty for a denial.
     * @param  ?PriceDenialReason  $reason  Why the rule denies the price; null when it does not.
     * @param  ?string  $denial  The same in words, for the log and the developer; null when it does not.
     */
    private function __construct(
        public array $adjustments,
        public ?PriceDenialReason $reason,
        public ?string $denial,
    ) {}

    /**
     * The rule prices the line, with these adjustments.
     *
     * @param  list<PriceAdjustment>  $adjustments  What it changes; empty where it changes nothing.
     */
    public static function priced(array $adjustments = []): self
    {
        return new self($adjustments, null, null);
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
