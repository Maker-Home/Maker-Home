<?php

declare(strict_types=1);

namespace Tests\Support\Integrations;

use App\Contracts\Capabilities\AccessRuleRequest;
use App\Contracts\Capabilities\AccessRuleVerdict;
use App\Contracts\Capabilities\PluginActionCall;
use App\Contracts\Capabilities\PluginNonsense;
use App\Contracts\Capabilities\PluginStore;
use App\Contracts\Capabilities\PluginTimedOut;
use App\Contracts\Capabilities\SessionListingRequest;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Psr7\Request;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * What the scripted plugins of a test do, by plugin name (INT-11): which of their calls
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

    /** @var array<string, list<SessionListingRequest>> Each listing a session publisher was handed, by plugin, in order. */
    public array $listings = [];

    /** @var array<string, \Closure(AccessRuleRequest, PluginStore): mixed> What each access rule plugin answers, by plugin. */
    private array $accessResults = [];

    /** @var array<string, \Closure(PluginStore): void> What each access rule plugin does as it is made, by plugin. */
    private array $onMaking = [];

    /** @var array<string, list<AccessRuleRequest>> Each request an access rule plugin was asked, by plugin, in order. */
    public array $accessRequests = [];

    /** @var array<string, list<array{0: string, 1: string}>> The problems with its settings each plugin reports, by plugin: a title and a detail. */
    public array $problems = [];

    /** @var array<string, \Closure(): list<object>> The sections each plugin that describes its page gives, by plugin; its own sections where none is set. */
    public array $pageSections = [];

    /** @var array<string, list<PluginActionCall>> Each press each plugin that describes its page was handed, by plugin, in order. */
    public array $pressed = [];

    /** How many seconds a slow call takes. */
    public const int SLOW_SECONDS = 120;

    /**
     * Make a call of a plugin misbehave.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  string  $action  The method.
     * @param  string  $how  `throw`, `nonsense`, `nonsenseValue`, `slow`, `timedOut` (the plugin's own time
     *                       out), `connectionLost` (a call out whose connection was reset, as the HTTP client
     *                       throws it, its address with a query string and a token), `databaseError` (a statement the
     *                       database refuses, which aborts a transaction around it), `writeThenThrow`, or `refuse`
     *                       (answer a refusal of its own).
     */
    public function misbehave(string $plugin, string $action, string $how): void
    {
        $this->misbehaviours[$plugin][$action] = $how;
    }

    /**
     * Script what an access rule plugin answers: a verdict, or anything else its answer is to be, after
     * whatever the answer does to its store or the database.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  \Closure(AccessRuleRequest, PluginStore): mixed  $answer  Its answer to each request.
     */
    public function respondToAccess(string $plugin, \Closure $answer): void
    {
        $this->accessResults[$plugin] = $answer;
    }

    /**
     * Script what an access rule plugin does as it is made, such as a write to its store.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  \Closure(PluginStore): void  $making  What it does, with its own store.
     */
    public function whenMade(string $plugin, \Closure $making): void
    {
        $this->onMaking[$plugin] = $making;
    }

    /**
     * Do what the test scripted an access rule plugin does as it is made: throw where it is told to
     * misbehave at `make`, and whatever {@see whenMade()} says.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  PluginStore  $store  The plugin's own store.
     */
    public function made(string $plugin, PluginStore $store): void
    {
        $this->before($plugin, 'make');
        $making = $this->onMaking[$plugin] ?? null;
        if ($making !== null) {
            $making($store);
        }
    }

    /**
     * What an access rule plugin answers a request: what the test scripted, or no opinion.
     *
     * @param  string  $plugin  The plugin's name.
     * @param  AccessRuleRequest  $request  The request.
     * @param  PluginStore  $store  The plugin's own store.
     */
    public function accessResult(string $plugin, AccessRuleRequest $request, PluginStore $store): mixed
    {
        $this->accessRequests[$plugin][] = $request;
        $answer = $this->accessResults[$plugin] ?? null;

        return $answer === null ? AccessRuleVerdict::noOpinion() : $answer($request, $store);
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
     * @throws \RuntimeException When the call is to throw, time out or lose its connection.
     */
    public function before(string $plugin, string $action): bool
    {
        $how = $this->misbehaviours[$plugin][$action] ?? null;
        if ($how === 'throw') {
            throw new \RuntimeException('The scripted plugin was told to throw.');
        }
        if ($how === 'timedOut') {
            throw new PluginTimedOut('The outside system did not answer the list within 27.0 seconds.');
        }
        if ($how === 'connectionLost') {
            $address = 'https://api.example.com/v1/contacts?%24filter=Email%20eq%20%27person%40example.org%27&token=tok_secret_value';
            $message = 'cURL error 56: Connection reset by peer (see https://curl.se/libcurl/c/libcurl-errors.html) for '.$address;

            throw new ConnectionException($message, 0, new ConnectException($message, new Request('GET', $address)));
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
