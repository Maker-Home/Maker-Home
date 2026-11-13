<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use App\Contracts\Capabilities\ProviderFailure;
use App\Contracts\Capabilities\ProviderNonsense;
use App\Contracts\Capabilities\ProviderTimedOut;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Integrations\ProviderFaultKind;
use App\Support\Integrations\InstalledProvider;
use App\Support\Integrations\IntegrationSettings;
use App\Support\Refusal;
use Illuminate\Http\Client\ConnectionException;
use Psr\Clock\ClockInterface;

/**
 * The boundary of every provider call (docs/design.md INT-11): a throw, a call past its time, or an
 * answer the contract does not allow becomes a recorded fault and a refusal, so a provider cannot fail
 * the core in any other way.
 *
 * A refusal the provider answers itself is its answer and passes through. Anything else that is not an
 * answer its contract allows is nonsense. A call that takes longer than the setting allows is a fault
 * of the kind `timedOut` even when it then answered, and its answer is not used: a provider call that
 * can be repeated carries an idempotency key, so the core's retry is safe. A throw is recorded by its
 * class, and by its message only when it is one of the contracts' own exceptions, whose messages are
 * written to be safe to keep (LOG-3).
 */
final readonly class ProviderGuard
{
    /**
     * @param  ProviderFaults  $faults  Records each fault.
     * @param  SettingsReader  $settings  How long a call may take.
     * @param  ClockInterface  $clock  Times each call.
     */
    public function __construct(
        private ProviderFaults $faults,
        private SettingsReader $settings,
        private ClockInterface $clock,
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
     *
     * @phpstan-param \Closure(): (TAnswer|Refusal) $call
     *
     * @return TAnswer|Refusal The answer; a refusal the provider gave, or one with code `unavailable` for a fault.
     */
    public function call(InstalledProvider $provider, string $action, \Closure $call, \Closure $allowed): mixed
    {
        $limit = $this->settings->integer(IntegrationSettings::CALL_SECONDS);
        $started = $this->clock->now();
        try {
            $answer = $call();
        } catch (\Throwable $thrown) {
            [$kind, $summary] = self::faultOf($thrown);

            return $this->fault($provider, $action, $kind, $summary);
        }
        $seconds = (float) $this->clock->now()->format('U.u') - (float) $started->format('U.u');
        if ($seconds > $limit) {
            return $this->fault($provider, $action, ProviderFaultKind::TimedOut, sprintf('It took %.1f seconds, past the limit of %d.', $seconds, $limit));
        }
        if (! $answer instanceof Refusal && ! $allowed($answer)) {
            return $this->fault($provider, $action, ProviderFaultKind::Nonsense, 'It answered with '.get_debug_type($answer).', which its contract does not allow.');
        }

        return $answer;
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
     */
    private function fault(InstalledProvider $provider, string $action, ProviderFaultKind $kind, string $summary): Refusal
    {
        $this->faults->record($provider, $action, $kind, $summary);

        return new Refusal(
            RefusalCode::Unavailable,
            "The {$provider->name()} provider could not do that just now. Try again shortly.",
            "The provider faulted at its boundary ({$kind->value}); the fault is recorded against it.",
        );
    }
}
