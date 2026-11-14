<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\ProviderFailure;
use App\Contracts\Capabilities\ProviderNonsense;
use App\Contracts\Capabilities\ProviderTimedOut;
use App\Contracts\Capabilities\SentMessage;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ProviderFaultKind;
use App\Enums\Integrations\ProviderWork;
use App\Support\Integrations\InstalledProvider;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Http\Client\ConnectionException;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * The boundary of every provider call (docs/design.md INT-11): a throw, a call past its time, or an
 * answer the contract does not allow becomes a recorded fault and a refusal, so a provider cannot fail
 * the core in any other way.
 *
 * A refusal the provider answers itself is its answer and passes through. Anything else that is not an
 * answer its contract allows is nonsense. A call that takes longer than its limit allows is a fault of
 * the kind `timedOut` even when it then answered, and its answer is not used, so the core asks again.
 * The one exception is a call whose answer says the outside system did something that cannot be undone
 * or repeated safely, which the caller names with `$keepLateAnswer`: a message a transport took. No
 * transport takes an idempotency key or keeps an answer (R101), so a send asked again would go twice and
 * the outside system's id for the first would be lost. Its late answer is still recorded as a fault, and
 * is passed on, so the message is recorded as sent. A throw is recorded by its
 * class, and by its message only when it is one of the contracts' own exceptions, whose messages are
 * written to be safe to keep (LOG-3). The limit is the setting `providerCallSeconds`, unless the call
 * names a setting of its own: storing a backup and giving one back move a whole backup, and are held to
 * `backupTransferSeconds` (OPS-34, R83).
 *
 * A call that answers is one log line at info (LOG-1): which provider, what for, the outcome (answered,
 * or the code of the refusal it gave), how long it took and, for a message it carried, its own id for it.
 * Making a provider is not a call out, and is logged only when it faults. A fault is logged where it is
 * recorded ({@see ProviderFaults}).
 *
 * Inside a transaction each call runs under a savepoint of its own, and a call that faults is rolled back
 * to it before its fault is recorded: nothing a faulting provider wrote is kept, and a database error it
 * caused (a deadlock, two first writes of one store key) leaves the caller's transaction usable, so the
 * fault is recorded and the caller is answered.
 */
final readonly class ProviderGuard
{
    /** The end of the action that makes a provider, which is not a call out. */
    private const string MAKE = '.make';

    /**
     * @param  ProviderFaults  $faults  Records each fault.
     * @param  SettingsReader  $settings  How long a call may take.
     * @param  ClockInterface  $clock  Times each call.
     * @param  ConnectionInterface  $database  The transaction each call is given a savepoint in.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ProviderFaults $faults,
        private SettingsReader $settings,
        private ClockInterface $clock,
        private ConnectionInterface $database,
        private LoggerInterface $log,
    ) {}

    /**
     * Make one call to a provider.
     *
     * @template TAnswer
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  string  $action  What it is asked to do, as `<capability>.<method>`.
     * @param  \Closure(): mixed  $call  The call.
     * @param  \Closure(mixed): bool  $allowed  Whether a value is an answer its contract allows; a
     *                                          refusal always is.
     * @param  string  $limitSetting  The setting that holds the call's limit, in seconds.
     * @param  bool  $keepLateAnswer  Whether an answer its contract allows, given after the limit, is
     *                                still passed on after its fault is recorded: for an answer that says
     *                                the outside system acted, which asking again would repeat.
     *
     * @phpstan-param \Closure(): (TAnswer|Refusal) $call
     *
     * @return TAnswer|Refusal The answer; a refusal the provider gave, or one with code `unavailable` for a fault.
     */
    public function call(InstalledProvider $provider, string $action, \Closure $call, \Closure $allowed, string $limitSetting = IntegrationSettings::CALL_SECONDS, bool $keepLateAnswer = false): mixed
    {
        $limit = $this->settings->integer($limitSetting);
        $savepoint = $this->database->transactionLevel() > 0;
        if ($savepoint) {
            $this->database->beginTransaction();
        }
        $level = $this->database->transactionLevel();
        $started = $this->clock->now();
        try {
            $answer = $call();
        } catch (\Throwable $thrown) {
            [$kind, $summary] = self::faultOf($thrown);

            return $this->fault($provider, $action, $kind, $summary, $savepoint ? $level : null);
        }
        $seconds = (float) $this->clock->now()->format('U.u') - (float) $started->format('U.u');
        if ($seconds > $limit) {
            $late = sprintf('It took %.1f seconds, past the limit of %d.', $seconds, $limit);
            if (! $keepLateAnswer || $answer instanceof Refusal || ! $allowed($answer)) {
                return $this->fault($provider, $action, ProviderFaultKind::TimedOut, $late, $savepoint ? $level : null);
            }
            $this->faults->record($provider, $action, ProviderFaultKind::TimedOut, $late.' Its answer is kept, since the outside system acted.');
        }
        if (! $answer instanceof Refusal && ! $allowed($answer)) {
            return $this->fault($provider, $action, ProviderFaultKind::Nonsense, 'It answered with '.get_debug_type($answer).', which its contract does not allow.', $savepoint ? $level : null);
        }
        if ($savepoint && $this->database->transactionLevel() === $level) {
            $this->database->commit();
        }
        if (! str_ends_with($action, self::MAKE)) {
            $this->log->info('Provider called', [
                'provider' => $provider->name(),
                'action' => $action,
                'outcome' => $answer instanceof Refusal ? $answer->code->value : 'answered',
                'durationMs' => (int) round($seconds * 1000),
                'reference' => $answer instanceof SentMessage ? $answer->providerMessageId : null,
            ]);
        }

        return $answer;
    }

    /**
     * The refusal of a call that acts, made of a provider that is history only: it is asked about the
     * past and nothing more (INT-15). Null when the call may be made.
     *
     * @param  InstalledProvider  $provider  The provider as it was handed out.
     * @param  string  $action  What it would be asked to do, as `<capability>.<method>`.
     */
    public function refuseActing(InstalledProvider $provider, string $action): ?Refusal
    {
        if (ProviderWork::Ongoing->allowedIn($provider->state)) {
            return null;
        }

        return new Refusal(
            RefusalCode::Unavailable,
            "The {$provider->name()} provider is kept for history only and does nothing new.",
            "A provider that is {$provider->state->value} is asked only about the past, not {$action} (INT-15).",
        );
    }

    /**
     * The kind of fault a throw is, and its summary.
     *
     * @param  \Throwable  $thrown  What the provider threw.
     * @return array{0: ProviderFaultKind, 1: string}
     */
    private static function faultOf(\Throwable $thrown): array
    {
        return match (true) {
            $thrown instanceof ProviderTimedOut => [ProviderFaultKind::TimedOut, $thrown->getMessage()],
            $thrown instanceof ConnectionException => [ProviderFaultKind::TimedOut, 'Its call out could not connect or timed out.'],
            $thrown instanceof ProviderNonsense => [ProviderFaultKind::Nonsense, $thrown->getMessage()],
            $thrown instanceof \TypeError, $thrown instanceof \ValueError => [ProviderFaultKind::Nonsense, 'It answered with a value of the wrong type ('.$thrown::class.').'],
            $thrown instanceof ProviderFailure => [ProviderFaultKind::Threw, $thrown->getMessage()],
            default => [ProviderFaultKind::Threw, 'It threw '.$thrown::class.'.'],
        };
    }

    /**
     * Record a fault and answer the core's refusal.
     *
     * @param  InstalledProvider  $provider  The provider.
     * @param  string  $action  What it was asked to do.
     * @param  ProviderFaultKind  $kind  How it faulted.
     * @param  string  $summary  What happened.
     * @param  ?int  $savepointLevel  The level of the call's savepoint, rolled back first; null for none.
     */
    private function fault(InstalledProvider $provider, string $action, ProviderFaultKind $kind, string $summary, ?int $savepointLevel): Refusal
    {
        while ($savepointLevel !== null && $this->database->transactionLevel() >= $savepointLevel) {
            $this->database->rollBack();
        }
        $this->faults->record($provider, $action, $kind, $summary);

        return new Refusal(
            RefusalCode::Unavailable,
            "The {$provider->name()} provider could not do that just now. Try again shortly.",
            "The provider faulted at its boundary ({$kind->value}); the fault is recorded against it.",
        );
    }
}
