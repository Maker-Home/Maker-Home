<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\ProviderNonsense;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What the scripted providers of a test do, by provider name (docs/design.md INT-11): which of their calls
 * throw, answer nonsense or take too long, which incoming calls fail to process, and what they processed.
 * The test binds one in the container, and every scripted provider it is handed reads it.
 */
final class ProviderScript
{
    /** @var array<string, array<string, string>> What a call does instead, by provider and action: throw, nonsense or slow. */
    private array $misbehaviours = [];

    /** @var array<string, list<string>> The ids of the incoming calls each provider fails to process. */
    private array $failing = [];

    /** @var array<string, list<string>> The ids of the incoming calls each provider processed, in order. */
    public array $processed = [];

    /** @var array<string, list<array{idempotencyKey: ?string, headers: array<string, string>}>> What each provider was handed with each call it processed. */
    public array $handed = [];

    /** How many seconds a slow call takes. */
    public const int SLOW_SECONDS = 120;

    /**
     * Make a call of a provider misbehave.
     *
     * @param  string  $provider  The provider's name.
     * @param  string  $action  The method.
     * @param  string  $how  `throw`, `nonsense`, `nonsenseValue`, `slow`, `databaseError` (a statement the
     *                       database refuses, which aborts a transaction around it), `writeThenThrow`, or `refuse`
     *                       (answer a refusal of its own).
     */
    public function misbehave(string $provider, string $action, string $how): void
    {
        $this->misbehaviours[$provider][$action] = $how;
    }

    /**
     * Make a provider fail, or stop failing, to process an incoming call.
     *
     * @param  string  $provider  The provider's name.
     * @param  string  $callId  The call's own id.
     * @param  bool  $fails  Whether it fails.
     */
    public function failProcessing(string $provider, string $callId, bool $fails = true): void
    {
        $this->failing[$provider] = array_values(array_diff($this->failing[$provider] ?? [], [$callId]));
        if ($fails) {
            $this->failing[$provider][] = $callId;
        }
    }

    /**
     * Whether a provider fails to process a call.
     *
     * @param  string  $provider  The provider's name.
     * @param  string  $callId  The call's own id.
     */
    public function failsProcessing(string $provider, string $callId): bool
    {
        return in_array($callId, $this->failing[$provider] ?? [], true);
    }

    /**
     * Do what the script says before a call: throw, or let the time run past the limit.
     *
     * @param  string  $provider  The provider's name.
     * @param  string  $action  The method.
     * @return bool Whether the call is to answer nonsense.
     *
     * @throws \RuntimeException When the call is to throw.
     */
    public function before(string $provider, string $action): bool
    {
        $how = $this->misbehaviours[$provider][$action] ?? null;
        if ($how === 'throw') {
            throw new \RuntimeException('The scripted provider was told to throw, with words that must not reach the record.');
        }
        if ($how === 'slow') {
            Carbon::setTestNow(Carbon::now()->addSeconds(self::SLOW_SECONDS));
        }
        if ($how === 'nonsenseValue') {
            throw new ProviderNonsense('A value it answered breaks its contract.');
        }
        if ($how === 'databaseError') {
            DB::select('SELECT 1 / 0');
        }

        return $how === 'nonsense';
    }

    /**
     * Whether a call of a provider is to answer a refusal of its own.
     *
     * @param  string  $provider  The provider's name.
     * @param  string  $action  The method.
     */
    public function refuses(string $provider, string $action): bool
    {
        return ($this->misbehaviours[$provider][$action] ?? null) === 'refuse';
    }

    /**
     * Whether a call of a provider is to write to its store and then throw.
     *
     * @param  string  $provider  The provider's name.
     * @param  string  $action  The method.
     */
    public function writesThenThrows(string $provider, string $action): bool
    {
        return ($this->misbehaviours[$provider][$action] ?? null) === 'writeThenThrow';
    }
}
