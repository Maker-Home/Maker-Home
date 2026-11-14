<?php

declare(strict_types=1);

namespace App\Support\Seams;

use App\Contracts\Pricing\PriceRequest;
use App\Contracts\Pricing\PriceRule;
use App\Contracts\Pricing\PriceVerdict;
use App\Contracts\Pricing\TaxRule;
use App\Contracts\Pricing\TaxVerdict;
use App\Enums\Pricing\PriceDenialReason;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;
use Illuminate\Database\ConnectionInterface;
use Psr\Log\LoggerInterface;

/**
 * The one way a price rule or a tax rule is asked (docs/design.md INT-10, D103): a rule that throws has
 * denied the price, with the reason {@see PriceDenialReason::RuleFailed}, and is never skipped, so a
 * charge whose price a rule could not work out is never made.
 *
 * A rule that throws is a fault that stops charges, so it is logged at error, which alerts and reaches the
 * system faults queue (INT-10, LOG-5), with the rule's name and the class of what it threw and never its
 * message: a query's message carries its statement with the values bound in, and an outside call's its
 * address and body (LOG-3).
 *
 * Inside a transaction each rule is asked under a savepoint of its own, rolled back when it throws: a rule
 * whose read failed leaves the caller's transaction usable, so the caller can still record why the price
 * was denied.
 */
final readonly class RuleCalls
{
    /**
     * @param  LoggerInterface  $log  Where a rule's fault is written.
     * @param  ConnectionInterface  $database  The transaction each rule is given a savepoint in.
     */
    public function __construct(
        private LoggerInterface $log,
        private ConnectionInterface $database,
    ) {}

    /**
     * A price rule's answer for one line.
     *
     * @param  PriceRule  $rule  The rule.
     * @param  DueItem  $item  The line.
     * @param  PriceRequest  $request  The whole request.
     */
    public function price(PriceRule $rule, DueItem $item, PriceRequest $request): PriceVerdict
    {
        $verdict = $this->ask($rule->name(), static fn (): PriceVerdict => $rule->adjust($item, $request));

        return $verdict ?? PriceVerdict::failed("The price rule {$rule->name()} failed, so the price is denied.");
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
        $verdict = $this->ask($rule->name(), static fn (): TaxVerdict => $rule->tax($item, $beforeTax, $request));

        return $verdict ?? TaxVerdict::failed("The tax rule {$rule->name()} failed, so the price is denied.");
    }

    /**
     * Ask a rule, under a savepoint where a transaction is open.
     *
     * @template TVerdict of PriceVerdict|TaxVerdict
     *
     * @param  string  $rule  The rule's name, for the log.
     * @param  \Closure(): TVerdict  $call  The question.
     * @return ?TVerdict The rule's answer; null where it threw, its fault logged and its savepoint rolled
     *                   back.
     */
    private function ask(string $rule, \Closure $call): PriceVerdict|TaxVerdict|null
    {
        $savepoint = $this->database->transactionLevel() > 0;
        if ($savepoint) {
            $this->database->beginTransaction();
        }
        $level = $this->database->transactionLevel();
        try {
            $verdict = $call();
        } catch (\Throwable $fault) {
            while ($savepoint && $this->database->transactionLevel() >= $level) {
                $this->database->rollBack();
            }
            $this->log->error('A pricing rule failed and its price is denied', ['rule' => $rule, 'fault' => $fault::class]);

            return null;
        }
        if ($savepoint && $this->database->transactionLevel() === $level) {
            $this->database->commit();
        }

        return $verdict;
    }
}
