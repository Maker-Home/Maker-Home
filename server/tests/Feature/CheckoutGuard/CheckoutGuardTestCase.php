<?php

declare(strict_types=1);

namespace Tests\Feature\CheckoutGuard;

use App\Contracts\ActorContext;
use App\Contracts\Authorizer;
use App\Contracts\CallerIdentifier;
use App\Contracts\Capabilities\ChallengeInterface;
use App\Contracts\Payments\CheckoutAttempt;
use App\Contracts\Payments\CheckoutGuard;
use App\Contracts\SettingsReader;
use App\Contracts\System\Alerts;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\Integrations\PluginState;
use App\Http\Requests\CheckoutGuard\PausePublicCheckoutRequest;
use App\Http\Requests\PagedListRequest;
use App\Services\CheckoutGuard\CheckoutChallenges;
use App\Services\CheckoutGuard\CheckoutPauses;
use App\Services\Integrations\PluginAdministration;
use App\Services\Integrations\PluginFolders;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\Caller;
use App\Support\Challenges\ChallengeSettings;
use App\Support\Challenges\SentChallengeAnswer;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\SettingDeclarations;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\ApiTestCase;
use Tests\Support\Api\ScriptedAuthorizer;
use Tests\Support\Api\ScriptedCallerIdentifier;
use Tests\Support\CheckoutGuard\GuardWindows;
use Tests\Support\CheckoutGuard\TestChallengePlugin;
use Tests\Support\FakeActorContext;
use Tests\Support\MemoryLogger;
use Tests\Support\StaticSettings;
use Tests\Support\System\RecordingAlerts;

/**
 * The base of the checkout guard's tests. The guard's state is global, one for the whole server, so each
 * test begins with no pause holding and in an hour of its own, hours later than any test before it in
 * the run, so no count or claim of another test is in its window, and ends by resuming whatever pause it
 * left, before its clock is put back, so nothing it did holds for what runs next. Each has a challenge plugin of its own,
 * installed and turned on as an admin would and named in the settings, so a caller who is nobody answers
 * its challenge before every checkout ({@see start()}), every setting at its default as a
 * value it can change, alerts recorded, a log in memory, and callers named by bearer token with the
 * permissions the test gives them. Addresses, email addresses and events are its own.
 */
abstract class CheckoutGuardTestCase extends ApiTestCase
{
    protected StaticSettings $settings;

    protected RecordingAlerts $alerts;

    protected MemoryLogger $log;

    protected ScriptedCallerIdentifier $callers;

    protected ScriptedAuthorizer $permissions;

    protected PublicIdGenerator $ids;

    /** The test's challenge plugin, as installed. */
    protected InstalledPlugin $challengePlugin;

    /** The folder the test's challenge plugins are placed in. */
    protected string $pluginRoot;

    /** How many addresses the run has handed out. */
    private static int $addresses = 0;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(GuardWindows::next());

        $values = [];
        foreach ($this->app->make(SettingDeclarations::class)->all() as $name => $declaration) {
            $values[$name] = $declaration->default;
        }
        $this->settings = new StaticSettings($values);
        $this->swap(SettingsReader::class, $this->settings);
        $this->alerts = new RecordingAlerts;
        $this->swap(Alerts::class, $this->alerts);
        $this->log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $this->log);
        $this->callers = new ScriptedCallerIdentifier;
        $this->swap(CallerIdentifier::class, $this->callers);
        $this->permissions = new ScriptedAuthorizer;
        $this->swap(Authorizer::class, $this->permissions);
        $this->ids = $this->app->make(PublicIdGenerator::class);
        TestChallengePlugin::$refusing = false;
        TestChallengePlugin::$lastAddress = null;

        $this->pluginRoot = sys_get_temp_dir().'/checkoutGuardPlugins-'.$this->ids->next()->value;
        $this->challengePlugin = $this->placeChallengePlugin();
        $this->settings->set(ChallengeSettings::PLUGIN, $this->challengePlugin->id->value);
        $this->asAdmin(fn (): null => $this->app->make(CheckoutPauses::class)->resume());
        $this->travel(2)->minutes();
    }

    #[\Override]
    protected function tearDown(): void
    {
        $this->asAdmin(fn (): null => $this->app->make(CheckoutPauses::class)->resume());
        parent::tearDown();
    }

    /**
     * Call an operation, as the base class does, and then forget the form request the call bound, so a
     * second call to the same operation in one test is handed its own input.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $uri  The path, with any query.
     * @param  ?array<string, mixed>  $body  The JSON body; null sends none.
     * @param  array<string, string>  $headers  Headers to send.
     * @return TestResponse<Response>
     */
    #[\Override]
    protected function callOperation(string $method, string $uri, ?array $body = null, array $headers = []): TestResponse
    {
        $response = parent::callOperation($method, $uri, $body, $headers);
        foreach ([PagedListRequest::class, PausePublicCheckoutRequest::class] as $formRequest) {
            $this->app->forgetInstance($formRequest);
        }

        return $response;
    }

    /**
     * The guard as the application binds it.
     */
    protected function guard(): CheckoutGuard
    {
        return $this->app->make(CheckoutGuard::class);
    }

    /**
     * Ask the guard whether a checkout may start, sent as a page sends it: with a passing answer to a
     * fresh challenge, which a caller who is nobody answers while the test's challenge plugin is on.
     *
     * @param  CheckoutAttempt  $attempt  Who starts it.
     */
    protected function start(CheckoutAttempt $attempt): true|Refusal
    {
        return $this->guard()->checkStart($attempt, $this->answer());
    }

    /**
     * A passing answer to a fresh checkout's challenge from the test's plugin.
     */
    protected function answer(): string
    {
        $challenge = $this->app->make(CheckoutChallenges::class)->issue('192.0.2.1');
        $this->assertNotInstanceOf(Refusal::class, $challenge);

        return $this->passingAnswer($challenge->challengeId);
    }

    /**
     * A public checkout attempt from an address of the test's own.
     *
     * @param  ?string  $email  The email address typed; null for none.
     * @param  ?string  $address  The address; null for one of the test's own.
     * @param  ?string  $sessionId  The event; null for none.
     * @param  ?string  $linkId  The link it came through; null for none.
     */
    protected function checkoutAttempt(?string $email = null, ?string $address = null, ?string $sessionId = null, ?string $linkId = null): CheckoutAttempt
    {
        return new CheckoutAttempt($address ?? $this->ownAddress(), $email, $linkId, $sessionId);
    }

    /**
     * A signed-in payer's attempt to pay their own invoice, from an address of the test's own.
     *
     * @param  PublicId  $payerId  The payer.
     * @param  ?string  $address  The address; null for one of the test's own.
     */
    protected function payerAttempt(PublicId $payerId, ?string $address = null): CheckoutAttempt
    {
        return new CheckoutAttempt($address ?? $this->ownAddress(), payerPersonId: $payerId->value);
    }

    /**
     * Note some declines, each outside any transaction and each under an attempt id of its own.
     *
     * @param  int  $count  How many.
     * @param  \Closure(int): CheckoutAttempt  $attempt  The attempt of each, by its number from 0.
     * @param  ?\Closure(int): ?string  $fingerprint  The method's fingerprint of each; null for none.
     */
    protected function decline(int $count, \Closure $attempt, ?\Closure $fingerprint = null): void
    {
        for ($i = 0; $i < $count; $i++) {
            $this->guard()->recordResult($this->ids->next()->value, $attempt($i), $fingerprint === null ? null : $fingerprint($i), false);
        }
    }

    /**
     * An IPv6 /64 no other test of the run uses, in the range kept for documentation, as the start of an
     * address: its four groups and the colon after them, so four more groups, or `:1`, make one of its
     * addresses.
     */
    protected function ownIpv6Prefix(): string
    {
        $n = self::$addresses++;

        return sprintf('2001:db8:%x:%x:', intdiv($n, 65536), $n % 65536);
    }

    /**
     * An email address of the test's own.
     */
    protected function ownEmail(): string
    {
        return 'payer-'.$this->ids->next()->value.'@example.org';
    }

    /**
     * An IPv4 address no other test of the run uses, in the half of the range kept for benchmarks that
     * holds single addresses.
     *
     * @throws \LogicException When the run has used them all.
     */
    protected function ownAddress(): string
    {
        $n = self::$addresses++;
        if ($n >= 254 * 256) {
            throw new \LogicException('The run has used every address kept for these tests.');
        }

        return '198.18.'.intdiv($n, 254).'.'.($n % 254 + 1);
    }

    /**
     * The answer that passes a challenge the guard gave.
     *
     * @param  string  $challengeId  The challenge's id, as the guard gave it.
     */
    protected function passingAnswer(string $challengeId): string
    {
        $read = SentChallengeAnswer::read($challengeId.'.x');
        $this->assertNotNull($read);

        return $challengeId.'.'.TestChallengePlugin::passingResponse($read->challengeId);
    }

    /**
     * A person signed in with a token of the given scope; the token is the person's id.
     *
     * @param  TokenScope  $scope  The token's scope.
     * @return array{0: PublicId, 1: array<string, string>} The person, and the header that names them.
     */
    protected function person(TokenScope $scope = TokenScope::Everything): array
    {
        $personId = $this->ids->next();
        $credential = CredentialType::Token;
        $this->callers->accept($personId->value, new Caller($credential, $personId, $this->ids->next(), [$scope]));

        return [$personId, ['Authorization' => 'Bearer '.$personId->value]];
    }

    /**
     * Run some work in a transaction, as an admin acting.
     *
     * @template TResult
     *
     * @param  \Closure(): TResult  $work  The work.
     * @return TResult
     */
    protected function asAdmin(\Closure $work): mixed
    {
        return $this->app->make(ActorContext::class)->actingAs(FakeActorContext::person(), static fn (): mixed => DB::transaction($work));
    }

    /**
     * Install a challenge plugin in the test's own folder and put it in use as an admin would; the
     * registry reads that folder alone, so the plugins in use are the test's own.
     */
    protected function placeChallengePlugin(): InstalledPlugin
    {
        $root = $this->pluginRoot;
        $name = 'Challenge'.$this->ids->next()->value;
        mkdir($root.'/'.$name, 0o700, true);
        file_put_contents($root.'/'.$name.'/manifest.json', json_encode([
            'name' => $name,
            'version' => '1.0.0',
            'description' => 'A challenge for the checkout guard\'s tests.',
            'capability' => 'challengeInterface',
            'contractVersion' => ChallengeInterface::VERSION,
            'class' => TestChallengePlugin::class,
            'abilities' => [],
            'settings' => [],
            'leastAuthority' => 'Nothing outside this process.',
            'services' => [],
            'listensTo' => [],
            'local' => true,
        ], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->swap(PluginFolders::class, new PluginFolders([$root], $this->log));
        $this->app->forgetInstance(PluginRegistry::class);
        $this->app->forgetInstance(CheckoutGuard::class);
        $registry = $this->app->make(PluginRegistry::class);
        $found = null;
        foreach ($registry->installed() as $plugin) {
            if ($plugin->name() === $name) {
                $found = $plugin;
            }
        }
        $this->assertInstanceOf(InstalledPlugin::class, $found);
        $administration = $this->app->make(PluginAdministration::class);
        $inUse = $this->asAdmin(static fn (): InstalledPlugin|Refusal => $administration->changeState($found, PluginState::InUse));
        $this->assertInstanceOf(InstalledPlugin::class, $inUse);

        return $inUse;
    }
}
