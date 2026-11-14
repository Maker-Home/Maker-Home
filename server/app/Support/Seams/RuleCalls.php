<?php

declare(strict_types=1);

namespace App\Support\Seams;

use App\Contracts\Pricing\PriceRequest;
use App\Contracts\Pricing\PriceRule;
use App\Contracts\Pricing\PriceVerdict;
use App\Contracts\Pricing\TaxRule;
use App\Contracts\Pricing\TaxVerdict;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;
use Psr\Log\LoggerInterface;

/**
 * The one way a price rule or a tax rule is asked (docs/design.md INT-10, D103): a rule that throws has
 * denied the price, with its own reason, and is never skipped, so a charge whose price a rule could not
 * work out is never made. The fault is logged as a warning with the rule's name; what it threw is kept
 * from the verdict's reason, which may reach a developer.
 */
final readonly class RuleCalls
{
    /**
     * @param  LoggerInterface  $log  Where a rule's fault is written.
     */
    public function __construct(private LoggerInterface $log) {}

    /**
     * A price rule's answer for one line.
     *
     * @param  PriceRule  $rule  The rule.
     * @param  DueItem  $item  The line.
     * @param  PriceRequest  $request  The whole request.
     */
    public function price(PriceRule $rule, DueItem $item, PriceRequest $request): PriceVerdict
    {
        try {
            return $rule->adjust($item, $request);
        } catch (\Throwable $fault) {
            $this->logFault($rule->name(), $fault);

            return PriceVerdict::denied("The price rule {$rule->name()} failed, so the price is denied.");
        }
    }

    /**
     * A tax rule's answer for one line.
     *
     * @param  TaxRule  $rule  The rule.
     * @param  DueItem  $item  The line.
     * @param  Money  $beforeTax  The line's price after the price rules.
     * @param  PriceRequest  $request  The whole request.
     */
    public function tax(TaxRule $rule, DueItem $item, Money $beforeTax, PriceRequest $request): TaxVerdict
    {
        try {
            return $rule->tax($item, $beforeTax, $request);
        } catch (\Throwable $fault) {
            $this->logFault($rule->name(), $fault);

            return TaxVerdict::denied("The tax rule {$rule->name()} failed, so the price is denied.");
        }
    }

    /**
     * Write a rule's fault to the log.
     *
     * @param  string  $rule  The rule's name.
     * @param  \Throwable  $fault  What it threw.
     */
    private function logFault(string $rule, \Throwable $fault): void
    {
        $this->log->warning('A pricing rule failed and its price is denied', ['rule' => $rule, 'fault' => $fault::class, 'faultMessage' => $fault->getMessage()]);
    }
}
