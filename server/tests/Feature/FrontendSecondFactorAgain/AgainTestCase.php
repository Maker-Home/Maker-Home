<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecondFactorAgain;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\Permissions\SystemAdmins;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\SignIn\SignInSessionType;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\Permissions\PermissionFunction;
use App\Services\SecondFactor\SecondFactorCheckService;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SecondFactor\SessionRolePowers;
use App\Services\SecondFactor\WrongAnswers;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SecondFactor\PasskeyAddress;
use App\Support\SignIn\SignInSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider as AuthenticatorCodes;
use Laravel\Fortify\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\FirstParty\FirstPartyTestCase;
use Tests\Support\MemoryLogger;
use Tests\Support\SecondFactor\ClockedAppCodes;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * The base of the tests of the second factor given again on a first-party frontend: the tag's two
 * operations through the whole kernel, called through a frontend of the test's own with a marked key, the
 * person's token and a browser's handle signed in to the session that token names. The second factor
 * part's real services run, the log is kept in memory, and an authenticator app's codes are made from its
 * secret for the time step now or one either side, as the server accepts them. The test's time stands
 * still unless the test moves it, and the server's checker reads the same clock, so a code drawn for a
 * step is checked against that step however slowly the run goes.
 */
abstract class AgainTestCase extends FirstPartyTestCase
{
    /** Where the step is begun. */
    protected const string BEGIN = '/api/v1/frontendReauthentications/secondFactorAgainSteps';

    /** Where it is answered. */
    protected const string GIVE = '/api/v1/frontendReauthentications/secondFactorAgainAnswers';

    /** A role holder's operation, refused while the role's powers have paused. */
    protected const string ROLES = '/api/v1/roles';

    /** The tables a secret could leak into. */
    private const array LEAK_TABLES = ['audit_entries', 'audit_sensitive_values', 'log_entries', 'hook_outbox', 'security_events', 'idempotency_keys', 'jobs', 'failed_jobs'];

    protected MemoryLogger $log;

    protected SecondFactorService $factors;

    protected Google2FA $codes;

    /** @var array<string, list<int>> The time steps each app's codes were drawn for, by secret. */
    private array $stepsUsed = [];

    /**
     * Each leak table's highest id when the test began, so only this test's rows are read.
     *
     * @var array<string, int>
     */
    private array $before = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        // The test's time stands still, and the app's codes are made and checked by its clock alone.
        $this->freezeTime();
        $this->codes = new ClockedAppCodes($this->app->make(ClockInterface::class));
        $this->app->instance(AuthenticatorCodes::class, new TwoFactorAuthenticationProvider($this->codes));
        // What the run's first test made holds the announcer, the settings and the log that were bound then.
        foreach ([
            SecondFactorService::class, SecondFactorStates::class, SecondFactorCheckService::class, SecondFactorChecks::class, WrongAnswers::class,
            SessionRolePowers::class, RolePowers::class, PermissionFunction::class, PermissionAnswer::class,
        ] as $holds) {
            $this->app->forgetInstance($holds);
        }
        $this->factors = $this->app->make(SecondFactorService::class);
        foreach (self::LEAK_TABLES as $table) {
            $this->before[$table] = (int) DB::table($table)->max('id');
        }
    }

    /**
     * A person with an authenticator app whose secret the test holds, signed in to a browser's session
     * with a second factor just proven, with a token for that session and a handle signed in to it.
     *
     * @param  bool  $roleHolder  Whether the person is made a system admin first.
     * @return array{person: Person, secret: string, recoveryCodes: list<string>, session: SignInSession, headers: array<string, string>, handle: string}
     */
    protected function signedInWithApp(bool $roleHolder = false): array
    {
        $person = $this->people->withSignIn();
        if ($roleHolder) {
            $this->app->make(SystemAdmins::class)->make($person);
        }
        $secret = $this->factors->newAuthenticator($person)->secret;
        $this->stepsUsed[$secret] = [(int) $this->codes->getTimestamp()];
        $setUp = $this->factors->setUpAuthenticator($person, 'Phone', $secret, $this->codes->oathTotp($secret, $this->stepsUsed[$secret][0]));
        $this->assertInstanceOf(FactorSetUp::class, $setUp);
        $browser = $this->signedInAs($person, secondFactor: false);
        $this->assertTrue($this->app->make(SecondFactorChecks::class)->checkCode($browser['session'], $this->nextCode($secret)), 'The app\'s code proves the second factor in the session.');

        return ['secret' => $secret, 'recoveryCodes' => $setUp->recoveryCodes, ...$browser];
    }

    /**
     * A person signed in, through the fixture, with a token for the session and a handle signed in to it.
     *
     * @param  Person  $person  The person.
     * @param  bool  $secondFactor  Whether a second factor is proven in the session, an app of the fixture's own being set up for it.
     * @return array{person: Person, session: SignInSession, headers: array<string, string>, handle: string}
     */
    protected function signedInAs(Person $person, bool $secondFactor = true): array
    {
        $signedIn = $this->callers->signedIn($person, secondFactor: $secondFactor);

        return [
            'person' => $person,
            'session' => $signedIn['session'],
            'headers' => $signedIn['headers'],
            'handle' => $this->frontends->signedInHandle($this->frontend, $signedIn['session']),
        ];
    }

    /**
     * The person's browsers' sign-in sessions that have not ended, newest last.
     *
     * @param  Person  $person  The person.
     * @return list<SignInSession>
     */
    protected function openSessionsOf(Person $person): array
    {
        return array_values((new SignInSession)->newQuery()->where('person_id', $person->id)->where('type', SignInSessionType::Browser->value)
            ->whereNull('ended_at')->orderBy('id')->get()->all());
    }

    /**
     * Let a role's powers pause, as an idle session's do.
     */
    protected function idleUntilPowersPause(): void
    {
        $this->travel($this->settings->integer(SignInSettings::ROLE_POWERS_IDLE_SECONDS) + 60)->seconds();
    }

    /**
     * Begin the step through the frontend.
     *
     * @param  array{headers: array<string, string>, handle: string}  $browser  The token and the handle.
     * @param  ?array<string, mixed>  $body  The body; null sends none.
     * @return TestResponse<Response>
     */
    protected function begin(array $browser, ?array $body = null): TestResponse
    {
        return $this->callOperation('POST', self::BEGIN, $body, $this->frontend->headers($browser['handle'], $browser['headers']));
    }

    /**
     * Give the second factor again through the frontend.
     *
     * @param  array{headers: array<string, string>, handle: string}  $browser  The token and the handle.
     * @param  array<string, mixed>  $body  The body.
     * @return TestResponse<Response>
     */
    protected function give(array $browser, array $body): TestResponse
    {
        return $this->callOperation('POST', self::GIVE, $body, $this->frontend->headers($browser['handle'], $browser['headers']));
    }

    /**
     * Register a passkey for a person at an address, as the second factor part does for a request made
     * there.
     *
     * @param  Person  $person  The person.
     * @param  string  $origin  The address; the frontend's, or the server's own.
     */
    protected function passkeyAt(Person $person, string $origin): SoftwareAuthenticator
    {
        $request = Request::create('https://server.example.org/api/v1/people', 'POST');
        if ($origin === $this->frontend->origin) {
            $request->attributes->set(PasskeyAddress::FIRST_PARTY_ORIGIN, $origin);
        }
        $this->app->instance('request', $request);
        $device = new SoftwareAuthenticator($origin);
        $registration = $this->factors->beginPasskey($person);
        $this->assertInstanceOf(FactorSetUp::class, $this->factors->registerPasskey($person, 'Security key', $registration->kept, $device->register($registration->forBrowser)));

        return $device;
    }

    /**
     * The server's own address, where a passkey made on its own pages belongs.
     */
    protected function serverOrigin(): string
    {
        return $this->app->make(PasskeyAddress::class)->serverOrigin();
    }

    /**
     * A code the app makes from the secret that no earlier code of this test was, for a time step the
     * checker takes now.
     *
     * @param  string  $secret  The app's secret.
     *
     * @throws \LogicException When a test draws more codes than one time step allows.
     */
    protected function nextCode(string $secret): string
    {
        $now = (int) $this->codes->getTimestamp();
        foreach ([$now + 1, $now - 1, $now] as $step) {
            if (! in_array($step, $this->stepsUsed[$secret] ?? [], true)) {
                $this->stepsUsed[$secret][] = $step;

                return $this->codes->oathTotp($secret, $step);
            }
        }

        throw new \LogicException('A test draws at most two codes beside the one its set-up used, within one time step.');
    }

    /**
     * A code that is not right for the secret now, nor either side of now.
     *
     * @param  string  $secret  The app's secret.
     */
    protected function wrongCode(string $secret): string
    {
        $now = (int) $this->codes->getTimestamp();
        $right = [$this->codes->oathTotp($secret, $now - 1), $this->codes->oathTotp($secret, $now), $this->codes->oathTotp($secret, $now + 1)];
        for ($candidate = 0; ; $candidate++) {
            $code = str_pad((string) $candidate, 6, '0', STR_PAD_LEFT);
            if (! in_array($code, $right, true)) {
                return $code;
            }
        }
    }

    /**
     * Fail if any log line, with any exception it reports and that exception's trace, any row this test
     * stored where a secret could leak, any browser's session or any of the texts given holds one of the
     * values, looked for as a whole word.
     *
     * @param  list<string>  $values  The secrets.
     * @param  list<string>  $texts  Bodies of answers, and anything else to search.
     */
    protected function assertNowhere(array $values, array $texts = []): void
    {
        $everything = [...$texts, ...$this->sessionsHeld()];
        foreach ($this->log->entries() as $entry) {
            $everything[] = $entry['message'].' '.json_encode($entry['context']);
            foreach ($entry['context'] as $value) {
                for ($thrown = $value instanceof \Throwable ? $value : null; $thrown !== null; $thrown = $thrown->getPrevious()) {
                    $everything[] = $thrown->getMessage().' '.$thrown->getTraceAsString().' '.print_r(array_map(static fn (array $frame): mixed => $frame['args'] ?? [], $thrown->getTrace()), true);
                }
            }
        }
        foreach (self::LEAK_TABLES as $table) {
            $everything[] = (string) json_encode(DB::table($table)->where('id', '>', $this->before[$table])->get());
        }
        foreach ($values as $value) {
            $word = '/(?<![A-Za-z0-9])'.preg_quote($value, '/').'(?![A-Za-z0-9])/';
            foreach ($everything as $text) {
                $this->assertDoesNotMatchRegularExpression($word, $text, "The value {$value} is stored, logged or shown.");
            }
        }
    }
}
