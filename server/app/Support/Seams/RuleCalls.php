<?php

declare(strict_types=1);

namespace App\Support\Seams;

use App\Contracts\Capabilities\AccessRule;
use App\Contracts\Capabilities\AccessRuleRequest;
use App\Contracts\Capabilities\AccessRuleVerdict;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Pricing\PriceRequest;
use App\Contracts\Pricing\PriceRule;
use App\Contracts\Pricing\PriceVerdict;
use App\Contracts\Pricing\TaxRule;
use App\Contracts\Pricing\TaxVerdict;
use App\Enums\Integrations\PluginFaultType;
use App\Enums\Pricing\PriceDenialReason;
use App\Services\Integrations\PluginFaults;
use App\Services\Integrations\PluginGuard;
use App\Services\Queues\Facts\SystemFaults;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Integrations\PluginManifest;
use App\Support\Ledger\DueItem;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\QueryException;
use Psr\Log\LoggerInterface;

/**
 * The one way a price rule, a tax rule or a plugin's access rule is asked (docs/design.md INT-10, D103).
 *
 * A price rule or a tax rule that throws has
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
 *
 * A plugin's access rule is asked the same way, under a transaction of this class's own that is rolled
 * back whatever it answers, READ ONLY where the caller has none open ({@see readOnly()}), made and then
 * asked inside it through the plugin's guard ({@see PluginGuard::call()}, the
 * action {@see ACCESS_RULE_CHECK}, the limit `pluginCallSeconds`), so a throw, a call past its limit or an
 * answer that is not a verdict is a fault the guard records. A rule that changes the level of transactions,
 * leaves the transaction it was asked in, or answers {@see AccessRuleVerdict::failed()} itself, has failed
 * too, and its fault is recorded here.
 * Each fault outlasts the rollback ({@see PluginFaults}). A rule that failed is answered this class's own
 * failure, which counts as a denial, and is logged at error by its plugin's name and the class of what it
 * threw, never its message.
 */
final readonly class RuleCalls
{
    /** The action of an access rule's check, as a plugin's fault keeps it. */
    public const string ACCESS_RULE_CHECK = PluginManifest::ACCESS_RULE_ACTIONS.'.check';

    /** The setting, local to the transaction a rule's call is run in, that shows the call is still in it. */
    private const string CALL_MARK = 'mh.rule_call';

    /**
     * @param  LoggerInterface  $log  Where a rule's fault is written.
     * @param  ConnectionResolverInterface  $connections  The connection each rule is given a transaction of its own on. Its default connection is asked at each call.
     * @param  PluginGuard  $guard  The boundary of each call to a plugin's access rule.
     * @param  PluginFaults  $faults  Records a plugin's access rule that failed past its guard.
     */
    public function __construct(
        private LoggerInterface $log,
        private ConnectionResolverInterface $connections,
        private PluginGuard $guard,
        private PluginFaults $faults,
    ) {}

    /**
     * A plugin's access rule's answer for one request. The rule is made inside the call, so what its
     * constructor writes is rolled back with what its check writes. A rule that cannot be made, or whose
     * plugin does not fit, has failed as one that cannot answer has: it is never left out.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose rule it is, which is on.
     * @param  \Closure(\Closure(\Closure(): mixed): mixed, \Closure(string): void): (AccessRule|Refusal)  $make  Makes the rule inside the guard, the making wrapped in the first closure given and a fault's id told to the second; a refusal where it does not fit or could not be made.
     * @param  AccessRuleRequest  $request  Who, where, when and by what.
     */
    public function access(InstalledPlugin $plugin, \Closure $make, AccessRuleRequest $request): AccessRuleVerdict
    {
        $before = $this->connections->connection()->transactionLevel();
        $readOnly = $before === 0;
        $this->connections->connection()->beginTransaction();
        $faultId = null;
        $faulted = static function (string $id) use (&$faultId): void {
            $faultId = $id;
        };
        $rule = $make(fn (\Closure $call): mixed => $this->readOnly($readOnly, $call), $faulted);
        if (! $rule instanceof AccessRule) {
            $this->rollBackTo($before);

            return $this->accessFailed($plugin, null, $faultId, $plugin->unfit !== null);
        }
        if ($this->connections->connection()->transactionLevel() !== $before + 1) {
            $this->rollBackTo($before);

            return $this->accessFailed($plugin, null, $this->faults->record($plugin, self::ACCESS_RULE_CHECK, PluginFaultType::Nonsense, 'It changed the level of transactions while it was made.'), false);
        }
        /** @var array{thrown: ?string, found: ?int, left: ?int} $seen What the call saw: the class it threw, and the levels it found and left. */
        $seen = ['thrown' => null, 'found' => null, 'left' => null];
        $connections = $this->connections;
        $answer = $this->guard->call(
            $plugin,
            self::ACCESS_RULE_CHECK,
            // A closure, not an arrow function, so the levels and the throw it sees reach $seen and not a copy of it.
            function () use ($readOnly, $rule, $request, $connections, &$seen): mixed {
                return $this->readOnly($readOnly, static function () use ($rule, $request, $connections, &$seen): AccessRuleVerdict {
                    $seen['found'] = $connections->connection()->transactionLevel();
                    try {
                        return $rule->check($request);
                    } catch (\Throwable $thrown) {
                        $seen['thrown'] = $thrown::class;

                        throw $thrown;
                    } finally {
                        $seen['left'] = $connections->connection()->transactionLevel();
                    }
                });
            },
            static fn (mixed $answer): bool => $answer instanceof AccessRuleVerdict,
            IntegrationSettings::CALL_SECONDS,
            false,
            $faulted,
        );
        $leftOwn = $this->connections->connection()->transactionLevel() !== $before + 1;
        $this->rollBackTo($before);
        if (! $answer instanceof AccessRuleVerdict) {
            // The guard recorded its fault: a throw, a call past its limit or an answer that is not a verdict.
            return $this->accessFailed($plugin, $seen['thrown'], $faultId, false);
        }
        $fault = null;
        if ($leftOwn) {
            $fault = 'It left the transaction it was asked in.';
        } elseif ($seen['found'] !== $seen['left']) {
            $fault = "It left the level of transactions at {$seen['left']}, where it found it at {$seen['found']}.";
        } elseif ($answer->isFailed()) {
            $fault = 'It answered that it failed, which only the core says.';
        }
        if ($fault === null) {
            return $answer;
        }

        return $this->accessFailed($plugin, null, $this->faults->record($plugin, self::ACCESS_RULE_CHECK, PluginFaultType::Nonsense, $fault), false);
    }

    /**
     * Run a part of an access rule's call where no transaction of the caller's is open, under a savepoint
     * of its own that is READ ONLY, for the database to refuse any write, and that is rolled back whatever
     * the call answers, so it leaves nothing set for what follows, a fault's record among it. The default for
     * new transactions is read only too while it runs, so a rule that commits its way out of every
     * transaction still writes nothing. On every way out the default is read from the database and put back
     * where it differs from what it was, whatever the levels say. A call that left the transaction it was
     * run in, by committing out of it, whether or not it then opened transactions of its own back up to the
     * same level, is rolled back to no transaction at all, so the caller finds the level changed and fails
     * it. That is found by a setting local to the transaction the call was run in, which no other
     * transaction carries. A call that answered after the database refused one of its statements is
     * nonsense. Inside a caller's transaction the call is run as it is.
     *
     * @template TResult
     *
     * @param  bool  $applies  Whether no transaction of the caller's is open.
     * @param  \Closure(): TResult  $call  The part of the call.
     * @return TResult
     *
     * @throws PluginNonsense When the call answered after the database refused one of its statements.
     */
    private function readOnly(bool $applies, \Closure $call): mixed
    {
        if (! $applies) {
            return $call();
        }
        $connection = $this->connections->connection();
        $wasDefault = $this->readOnlyDefault();
        $mark = bin2hex(random_bytes(16));
        $connection->statement('SET LOCAL '.self::CALL_MARK." = '{$mark}'");
        $connection->beginTransaction();
        $level = $connection->transactionLevel();
        $connection->statement('SET LOCAL transaction_read_only = on');
        $connection->statement('SET default_transaction_read_only = on');
        $refused = false;
        try {
            $result = $call();
            if ($connection->transactionLevel() >= $level) {
                try {
                    $connection->selectOne('SELECT 1');
                } catch (QueryException) {
                    $refused = true;
                }
            }
        } finally {
            $left = $connection->transactionLevel() < $level;
            if (! $left) {
                $this->rollBackTo($level - 1);
                $found = $connection->selectOne('SELECT current_setting(?, true) AS mark', [self::CALL_MARK]);
                $left = ! is_object($found) || ($found->mark ?? null) !== $mark;
            }
            if ($left) {
                // It committed its way out: nothing of a caller's is open, so every level it left is rolled back.
                $this->rollBackTo(0);
            }
            if ($this->readOnlyDefault() !== $wasDefault) {
                // Set outside any transaction, so no rollback of one undoes it.
                $this->rollBackTo(0);
                $connection->statement("SET default_transaction_read_only = {$wasDefault}");
            }
        }
        if ($refused) {
            throw new PluginNonsense('The database refused one of its statements, and it answered all the same.');
        }

        return $result;
    }

    /**
     * The session's default for new transactions, as the database says it is now.
     *
     * @return 'on'|'off'
     */
    private function readOnlyDefault(): string
    {
        $default = $this->connections->connection()->selectOne('SHOW default_transaction_read_only');

        return is_object($default) && ($default->default_transaction_read_only ?? 'off') === 'on' ? 'on' : 'off';
    }

    /**
     * The failure of a plugin's access rule, logged at error by its plugin's name and the class of what it
     * threw, never its message. The line names the fault it reports where one is kept, and an unfit plugin's
     * report where its plugin does not fit, so the system faults queue shows the failure once, as that.
     *
     * @param  InstalledPlugin  $plugin  The plugin whose rule failed.
     * @param  ?string  $thrown  The class of what it threw; null where it threw nothing.
     * @param  ?string  $faultId  The id of the fault kept of it; null where none is.
     * @param  bool  $unfit  Whether it failed because its plugin does not fit, which is reported of the plugin.
     */
    private function accessFailed(InstalledPlugin $plugin, ?string $thrown, ?string $faultId, bool $unfit): AccessRuleVerdict
    {
        $context = ['plugin' => $plugin->name(), 'fault' => $thrown];
        if ($faultId !== null) {
            $context[PluginFaults::LOGGED_FAULT_ID] = $faultId;
        }
        if ($unfit) {
            $context[SystemFaults::SHOWN_AS] = SystemFaults::SHOWN_AS_UNFIT_PLUGIN;
        }
        $this->log->error('An access rule failed and counts as a denial', $context);

        return AccessRuleVerdict::failed("The access rule of the {$plugin->name()} plugin failed, so it counts as a denial.");
    }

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
