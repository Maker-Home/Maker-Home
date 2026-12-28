<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\PluginFailure;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\SentMessage;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\PluginFaultType;
use App\Support\Database\TransactionTry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Integrations\PluginFaultDetail;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Client\ConnectionException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The boundary of every plugin call (INT-11): a throw, a call past its time, or an answer the contract
 * does not allow becomes a recorded fault and a refusal, so a plugin cannot fail the core in any other way.
 *
 * A refusal the plugin answers itself passes through; anything else its contract does not allow is
 * nonsense. A call past its limit is a fault of the type `timedOut` even when it then answered, and its
 * answer is not used, unless the caller says the answer tells of something the outside system did that
 * asking again would repeat, such as a message a transport took (MSG-8), in which case the late answer is
 * recorded as a fault and passed on. A throw is recorded by its class and by its summary, which is its
 * message only when it is one of the contracts' own exceptions, written for an admin; its class, message
 * and causes are kept as its detail, with addresses stripped and secrets masked (LOG-3). The limit is the
 * setting `pluginCallSeconds` unless the call names a setting of its own (OPS-34). A call that answers is
 * one log line at info (LOG-1), and making a plugin is not a call out, logged only when it faults. Inside a
 * transaction each call runs under a savepoint of its own, rolled back before a fault is recorded, so
 * nothing a faulting plugin wrote is kept and the caller's transaction stays usable; such a call, making
 * a plugin aside, marks the try of the API write it is made in as never run again, since the outside
 * system may have acted (API-28).
 */
final readonly class PluginGuard
{
    /** The end of the action that makes a plugin, which is not a call out. */
    private const string MAKE = '.make';

    /**
     * @param  PluginFaults  $faults  Records each fault.
     * @param  SettingsReader  $settings  How long a call may take.
     * @param  ClockInterface  $clock  Times each call.
     * @param  ConnectionResolverInterface  $connections  The transaction each call is given a savepoint in. Its default connection is asked at each call.
     * @param  TransactionTry  $tries  The try of an API write open now, marked by a call made in it.
     */
    public function __construct(
        private PluginFaults $faults,
        private SettingsReader $settings,
        private ClockInterface $clock,
        private ConnectionResolverInterface $connections,
        private LoggerInterface $log,
        private TransactionTry $tries,
    ) {}

    /**
     * Make one call to a plugin.
     *
     * @template TAnswer
     *
     * @param  string  $action  What it is asked to do, as `<capability>.<method>`.
     * @param  \Closure(): mixed  $call  The call.
     * @param  \Closure(mixed): bool  $allowed  Whether a value is an answer its contract allows; a
     *                                          refusal always is.
     * @param  string  $limitSetting  The setting that holds the call's limit, in seconds.
     * @param  bool  $keepLateAnswer  Whether an answer its contract allows, given after the limit, is
     *                                still passed on after its fault is recorded: for an answer that says
     *                                the outside system acted, which asking again would repeat.
     * @param  ?\Closure(string): void  $faulted  Told the id of the fault a call that faulted is answered for,
     *                                            where it is kept, so a line the caller logs of it names it.
     *
     * @phpstan-param \Closure(): (TAnswer|Refusal) $call
     *
     * @return TAnswer|Refusal The answer; a refusal the plugin gave, or one with code `unavailable` for a fault.
     *
     * @throws \LogicException While the input of the call being answered names an id of none ({@see TransactionTry::assertMayCallOut()}).
     */
    public function call(InstalledPlugin $plugin, string $action, \Closure $call, \Closure $allowed, string $limitSetting = IntegrationSettings::CALL_SECONDS, bool $keepLateAnswer = false, ?\Closure $faulted = null): mixed
    {
        $this->tries->assertMayCallOut();
        $limit = $this->settings->integer($limitSetting);
        $savepoint = $this->connections->connection()->transactionLevel() > 0;
        if ($savepoint && ! str_ends_with($action, self::MAKE)) {
            $this->tries->markUnrepeatable();
        }
        if ($savepoint) {
            $this->connections->connection()->beginTransaction();
        }
        $level = $this->connections->connection()->transactionLevel();
        $started = $this->clock->now();
        try {
            $result = $call();
        } catch (\Throwable $thrown) {
            [$type, $summary, $detail] = self::faultOf($thrown, $limit);

            return $this->fault($plugin, $action, $type, $summary, $detail, $savepoint ? $level : null, $faulted);
        }
        $seconds = (float) $this->clock->now()->format('U.u') - (float) $started->format('U.u');
        if ($seconds > $limit) {
            $late = sprintf('It took %.1f seconds, past the limit of %d.', $seconds, $limit);
            if (! $keepLateAnswer || $result instanceof Refusal || ! $allowed($result)) {
                return $this->fault($plugin, $action, PluginFaultType::TimedOut, $late, null, $savepoint ? $level : null, $faulted);
            }
            $this->faults->record($plugin, $action, PluginFaultType::TimedOut, $late.' Its answer is kept, since the outside system acted.');
        }
        if (! $result instanceof Refusal && ! $allowed($result)) {
            return $this->fault($plugin, $action, PluginFaultType::Nonsense, 'It answered with '.get_debug_type($result).', which its contract does not allow.', null, $savepoint ? $level : null, $faulted);
        }
        if ($savepoint && $this->connections->connection()->transactionLevel() === $level) {
            $this->connections->connection()->commit();
        }
        if (! str_ends_with($action, self::MAKE)) {
            $this->log->info('Plugin called', [
                'plugin' => $plugin->name(),
                'action' => $action,
                'outcome' => $result instanceof Refusal ? $result->code->value : 'answered',
                'durationMs' => (int) round($seconds * 1000),
                'reference' => $result instanceof SentMessage ? $result->externalId : null,
            ]);
        }

        return $result;
    }

    /**
     * The type of fault a throw is, its summary and its detail.
     *
     * @param  int  $limit  The time limit the call had, in seconds.
     * @return array{0: PluginFaultType, 1: string, 2: string}
     */
    private static function faultOf(\Throwable $thrown, int $limit): array
    {
        [$type, $summary] = match (true) {
            $thrown instanceof PluginTimedOut => [PluginFaultType::TimedOut, $thrown->getMessage()],
            $thrown instanceof ConnectionException => [PluginFaultType::TimedOut, 'Its call out could not connect or timed out.'],
            $thrown instanceof PluginNonsense => [PluginFaultType::Nonsense, $thrown->getMessage()],
            $thrown instanceof \TypeError, $thrown instanceof \ValueError => [PluginFaultType::Nonsense, 'It answered with a value of the wrong type ('.$thrown::class.').'],
            $thrown instanceof PluginFailure => [PluginFaultType::Threw, $thrown->getMessage()],
            default => [PluginFaultType::Threw, 'It threw '.$thrown::class.'.'],
        };

        return [$type, $summary, PluginFaultDetail::of($thrown, $limit)];
    }

    /**
     * Record a fault and answer the core's refusal.
     *
     * @param  ?string  $detail  The throw behind it; null for a fault with no throw.
     * @param  ?int  $savepointLevel  The level of the call's savepoint, rolled back first; null for none.
     * @param  ?\Closure(string): void  $faulted  Told the fault's id, where it is kept.
     */
    private function fault(InstalledPlugin $plugin, string $action, PluginFaultType $type, string $summary, ?string $detail, ?int $savepointLevel, ?\Closure $faulted): Refusal
    {
        while ($savepointLevel !== null && $this->connections->connection()->transactionLevel() >= $savepointLevel) {
            $this->connections->connection()->rollBack();
        }
        $faultId = $this->faults->record($plugin, $action, $type, $summary, $detail);
        if ($faultId !== null && $faulted !== null) {
            $faulted($faultId);
        }

        return new Refusal(
            RefusalCode::Unavailable,
            "The {$plugin->name()} plugin could not do that just now. Try again shortly.",
            "The plugin faulted at its boundary ({$type->value}); the fault is recorded against it.",
        );
    }
}
