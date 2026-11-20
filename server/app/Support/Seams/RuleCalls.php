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
use Illuminate\Database\ConnectionResolverInterface;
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
 * A rule reads and never writes (INT-10), and that is held here rather than trusted: each rule is asked
 * under a transaction of this class's own, a savepoint inside the caller's or a transaction of its own
 * where none is open, and that is rolled back whatever the rule answers, so nothing it wrote is kept. A
 * rule whose read failed leaves the caller's transaction usable, so the caller can still record why the
 * price was denied. A rule that leaves the level of transactions other than it found it, by opening one
 * it does not close or by closing one it did not open, has failed: the level is put back where it can be,
 * its fault is logged as a throw's is, and the price is denied.
 *
 * A rule cannot say that it failed: a verdict it returns with the reason {@see PriceDenialReason::RuleFailed},
 * which only {@see PriceVerdict::failed()} and {@see TaxVerdict::failed()} give, is a fault like a throw,
 * logged at error and answered with this class's own failure.
 */
final readonly class RuleCalls
{
    /**
     * @param  LoggerInterface  $log  Where a rule's fault is written.
     * @param  ConnectionResolverInterface  $connections  The connection each rule is given a transaction of its own on. Its default connection is asked at each call.
     */
    public function __construct(
        private LoggerInterface $log,
        private ConnectionResolverInterface $connections,
    ) {}

    /**
     * A price rule's answer for one line.
     *
     * @param  PriceRule  $rule  The rule.
     * @param  DueItem  $item  The line.
     * @param  int  $position  The line's position among the request's items, from 0.
     * @param  PriceRequest  $request  The whole request.
     */
    public function price(PriceRule $rule, DueItem $item, int $position, PriceRequest $request): PriceVerdict
    {
        $verdict = $this->ask($rule->name(), static fn (): PriceVerdict => $rule->adjust($item, $position, $request));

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
     * Ask a rule under a transaction of this class's own, and roll it back whatever the rule answers.
     *
     * @template TVerdict of PriceVerdict|TaxVerdict
     *
     * @param  string  $rule  The rule's name, for the log.
     * @param  \Closure(): TVerdict  $call  The question.
     * @return ?TVerdict The rule's answer; null where it threw, left the level of transactions changed or
     *                   answered that it failed, its fault logged.
     */
    private function ask(string $rule, \Closure $call): PriceVerdict|TaxVerdict|null
    {
        $before = $this->connections->connection()->transactionLevel();
        $this->connections->connection()->beginTransaction();
        try {
            $verdict = $call();
        } catch (\Throwable $fault) {
            $this->rollBackTo($before);
            $this->log->error('A pricing rule failed and its price is denied', ['rule' => $rule, 'fault' => $fault::class]);

            return null;
        }
        $left = $this->connections->connection()->transactionLevel();
        $this->rollBackTo($before);
        if ($left !== $before + 1) {
            $this->log->error('A pricing rule left a transaction open or closed one it did not open, and its price is denied', ['rule' => $rule, 'levelFound' => $before + 1, 'levelLeft' => $left]);

            return null;
        }
        if ($verdict->reason === PriceDenialReason::RuleFailed) {
            $this->log->error('A pricing rule answered that it failed, and its price is denied', ['rule' => $rule]);

            return null;
        }

        return $verdict;
    }

    /**
     * Roll back every level above the one the call found, so nothing a rule wrote is kept.
     *
     * @param  int  $level  The level of transactions the call found.
     */
    private function rollBackTo(int $level): void
    {
        while ($this->connections->connection()->transactionLevel() > $level) {
            $this->connections->connection()->rollBack();
        }
    }
}
