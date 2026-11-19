<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\EventListingRequest;
use App\Contracts\Capabilities\PluginNonsense;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What the scripted plugins of a test do, by plugin name (docs/design.md INT-11): which of their calls
 * throw, answer nonsense or take too long, which incoming calls fail to process, and what they processed.
 * The test binds one in the container, and every scripted plugin it is handed reads it.
 */
final class PluginScript
{
    /** @var array<string, array<string, string>> What a call does instead, by plugin and action: throw, nonsense or slow. */
    private array $misbehaviours = [];

    /** @var array<string, list<string>> The ids of the incoming calls each plugin fails to process. */
    private array $failing = [];

    /** @var array<string, list<string>> The ids of the incoming calls each plugin processed, in order. */
    public array $processed = [];

    /** @var array<string, list<array{idempotencyKey: ?string, headers: array<string, string>}>> What each plugin was handed with each call it processed. */
    public array $handed = [];

    /** @var array<string, list<EventListingRequest>> Each listing an event publisher was handed, by plugin, in order. */
    public array $listings = [];

    /** How many seconds a slow call takes. */
    public const int SLOW_SECONDS = 120;

    /**
     * Make a call of a plugin misbehave.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  string  $action  The method.
     * @param  string  $how  `throw`, `nonsense`, `nonsenseValue`, `slow`, `databaseError` (a statement the
     *                       database refuses, which aborts a transaction around it), `writeThenThrow`, or `refuse`
     *                       (answer a refusal of its own).
     */
    public function misbehave(string $plugin, string $action, string $how): void
    {
        $this->misbehaviours[$plugin][$action] = $how;
    }

    /**
     * Make a plugin fail, or stop failing, to process an incoming call.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  string  $callId  The call's own id.
     * @param  bool  $fails  Whether it fails.
     */
    public function failProcessing(string $plugin, string $callId, bool $fails = true): void
    {
        $this->failing[$plugin] = array_values(array_diff($this->failing[$plugin] ?? [], [$callId]));
        if ($fails) {
            $this->failing[$plugin][] = $callId;
        }
    }

    /**
     * Whether a plugin fails to process a call.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  string  $callId  The call's own id.
     */
    public function failsProcessing(string $plugin, string $callId): bool
    {
        return in_array($callId, $this->failing[$plugin] ?? [], true);
    }

    /**
     * Do what the script says before a call: throw, or let the time run past the limit.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  string  $action  The method.
     * @return bool Whether the call is to answer nonsense.
     *
     * @throws \RuntimeException When the call is to throw.
     */
    public function before(string $plugin, string $action): bool
    {
        $how = $this->misbehaviours[$plugin][$action] ?? null;
        if ($how === 'throw') {
            throw new \RuntimeException('The scripted plugin was told to throw, with words that must not reach the record.');
        }
        if ($how === 'slow') {
            Carbon::setTestNow(Carbon::now()->addSeconds(self::SLOW_SECONDS));
        }
        if ($how === 'nonsenseValue') {
            throw new PluginNonsense('A value it answered breaks its contract.');
        }
        if ($how === 'databaseError') {
            DB::select('SELECT 1 / 0');
        }

        return $how === 'nonsense';
    }

    /**
     * Whether a call of a plugin is to answer a refusal of its own.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  string  $action  The method.
     */
    public function refuses(string $plugin, string $action): bool
    {
        return ($this->misbehaviours[$plugin][$action] ?? null) === 'refuse';
    }

    /**
     * Whether a call of a plugin is to write to its store and then throw.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  string  $action  The method.
     */
    public function writesThenThrows(string $plugin, string $action): bool
    {
        return ($this->misbehaviours[$plugin][$action] ?? null) === 'writeThenThrow';
    }
}
