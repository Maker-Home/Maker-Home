<?php

declare(strict_types=1);

namespace App\Services\Pricing;

use App\Contracts\Pricing\PriceQuotes;
use App\Contracts\Pricing\PriceRequest;
use App\Contracts\Pricing\PriceVerdict;
use App\Contracts\Pricing\TaxVerdict;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Pricing\PriceDenialReason;
use App\Support\Ledger\DueItem;
use App\Support\Ledger\PriceAdjustment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Pricing\PricingRules;
use App\Support\Refusal;
use App\Support\Stubs\RuleCalls;
use App\Support\System\SystemSettings;
use Psr\Log\LoggerInterface;

/**
 * The price quote (docs/design.md INT-10, PAY-65 to PAY-70, D103; the plan's decisions 3, 14 and 15): the
 * one place a thing to bill is priced, and the pricing part's fulfilment of the contract {@see PriceQuotes}.
 *
 * Every thing is first held to the organization's currency, and a thing in another is refused. Then, line
 * by line, each told to a rule by its position, every price rule runs in the fixed order
 * {@see PricingRules} gives, and then every tax rule, on the line's price after the price rules: a
 * discount comes off before tax. Each rule is asked through
 * {@see RuleCalls}, so a rule that throws denies the price. Any denial stops the whole quote with the
 * refusal its reason gives, so nothing is charged at a price a rule did not agree to, and a line that
 * would break the shape of a priced line is refused as a price that cannot be worked out. It writes
 * nothing: a code's use is claimed by whoever orders the charge ({@see DiscountRedemptions}).
 */
final readonly class PricingQuotes implements PriceQuotes
{
    /**
     * @param  RuleCalls  $calls  Asks each rule.
     * @param  PricingRules  $rules  The rules, in their order.
     * @param  SettingsReader  $settings  The organization's currency.
     * @param  LoggerInterface  $log  Where a denial somebody should know of, and a rule's answer that breaks
     *                                a line, are written.
     */
    public function __construct(
        private RuleCalls $calls,
        private PricingRules $rules,
        private SettingsReader $settings,
        private LoggerInterface $log,
    ) {}

    /**
     * Price the things to bill.
     *
     * @param  PriceRequest  $request  What to price.
     * @return list<PricedLine>|Refusal One priced line for each item, in the request's order; a refusal with
     *                                  code `currencyRefused` for an item in another currency,
     *                                  `codeRefused` for a code that cannot be used, `priceUnavailable` for
     *                                  a rule that denied or failed.
     */
    #[\Override]
    public function quote(PriceRequest $request): array|Refusal
    {
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        foreach ($request->items as $item) {
            if ($item->amount->currency !== $currency) {
                return self::refusal(PriceDenialReason::CurrencyRefused, "An item is in {$item->amount->currency}, and the organization charges in {$currency}.");
            }
        }
        $lines = [];
        foreach ($request->items as $position => $item) {
            $adjustments = [];
            foreach ($this->rules->priceRules as $rule) {
                $verdict = $this->calls->price($rule, $item, $position, $request);
                if ($verdict->isDenied()) {
                    return $this->denial($rule->name(), $item, $verdict);
                }
                $adjustments = [...$adjustments, ...$verdict->adjustments];
            }
            try {
                // An adjustment in another currency than its line's, or a sum too large, is a rule's answer a
                // priced line cannot hold, refused as the line's constructor refuses it.
                $beforeTax = array_reduce($adjustments, static fn (Money $sum, PriceAdjustment $adjustment): Money => $sum->plus($adjustment->amount), $item->amount);
                $taxes = [];
                $classKey = null;
                foreach ($this->rules->taxRules as $rule) {
                    $verdict = $this->calls->tax($rule, $item, $beforeTax, $request);
                    if ($verdict->isDenied()) {
                        return $this->denial($rule->name(), $item, $verdict);
                    }
                    $taxes = [...$taxes, ...$verdict->taxes];
                    $classKey = $verdict->classKey ?? $classKey;
                }
                $lines[] = new PricedLine($item, $adjustments, $taxes, $classKey);
            } catch (\InvalidArgumentException) {
                $this->log->error('A pricing rule answered a line that breaks the shape of a priced line, so the price is denied', ['type' => $item->type->value, 'forId' => $item->forId]);

                return self::refusal(PriceDenialReason::RuleFailed, 'A rule answered adjustments or taxes that a priced line cannot hold.');
            }
        }

        return $lines;
    }

    /**
     * The refusal a denial's reason gives, with the denial written to the log where somebody should know
     * of it: a price that cannot be worked out at error, since every attempt is refused until somebody
     * acts, and a line in a currency the rule does not price at warning. A refused code is the payer's
     * answer and is not logged here, and a rule that failed is logged by {@see RuleCalls} already.
     *
     * @param  string  $rule  The name of the rule that denied.
     * @param  DueItem  $item  The line it denied.
     * @param  PriceVerdict|TaxVerdict  $verdict  The denial.
     */
    private function denial(string $rule, DueItem $item, PriceVerdict|TaxVerdict $verdict): Refusal
    {
        $reason = $verdict->reason ?? PriceDenialReason::RuleFailed;
        $context = ['rule' => $rule, 'reason' => $reason->value, 'type' => $item->type->value, 'forId' => $item->forId];
        match ($reason) {
            PriceDenialReason::NotPriced => $this->log->error('A pricing rule could not price a line, so the price is refused', $context),
            PriceDenialReason::CurrencyRefused => $this->log->warning('A pricing rule refused a line in a currency it does not price', $context),
            PriceDenialReason::CodeRefused, PriceDenialReason::RuleFailed => null,
        };

        return self::refusal($reason, (string) $verdict->denial);
    }

    /**
     * The refusal of a reason, in the words a payer is shown for it.
     *
     * @param  PriceDenialReason  $reason  Why the price is denied.
     * @param  string  $words  Why, for the developer.
     */
    private static function refusal(PriceDenialReason $reason, string $words): Refusal
    {
        return match ($reason->refusalCode()) {
            RefusalCode::CodeRefused => DiscountRedemptions::refused(),
            RefusalCode::CurrencyRefused => new Refusal(RefusalCode::CurrencyRefused, 'This is not in the currency the organization charges in.', $words),
            default => new Refusal(RefusalCode::PriceUnavailable, 'The price cannot be worked out now, so nothing is charged. Try again shortly.', $words),
        };
    }
}
