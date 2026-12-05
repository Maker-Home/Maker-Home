<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecondFactorStep;

use App\Contracts\People\SecondFactorStates;
use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Enums\AddressVoucher;
use App\Enums\CredentialType;
use App\Enums\FrontendSignIn\FrontendSignInState;
use App\Enums\SignIn\SignInSessionType;
use App\Enums\SignInPages\LinkType;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\FirstParty\BrowserSessions;
use App\Services\Permissions\PermissionFunction;
use App\Services\SecondFactor\SecondFactorCheckService;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SecondFactor\SessionRolePowers;
use App\Services\SecondFactor\WrongAnswers;
use App\Services\SignIn\FrontendCodes;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInFlows;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\Refusal;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SignIn\IssuedSignInCode;
use App\Support\SignInPages\LinkOpened;
use App\Support\SignInPages\SignInOutcome;
use Database\Fixtures\SignInPagesFixture;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Once;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Laravel\Fortify\Contracts\TwoFactorAuthenticationProvider as AuthenticatorCodes;
use Laravel\Fortify\TwoFactorAuthenticationProvider;
use PragmaRX\Google2FA\Google2FA;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\FirstParty\FirstPartyTestCase;
use Tests\Support\Integrations\StoppedClock;
use Tests\Support\MemoryLogger;
use Tests\Support\SecondFactor\ClockedAppCodes;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * The base of the tests of the second factor's step on a first-party frontend: the tag's two operations
 * through the whole kernel, called through a frontend of the test's own with a marked key, on the browser
 * session a handle names, with the second factor part's real services and the log kept in memory.
 *
 * The first factor that leads to the step is given by the flow a first-party operation of signing in
 * calls ({@see SignInFlows}), run on the browser's session by the first-party step's own session start
 * ({@see BrowserSessions}) with the request facts that step leaves, as that operation would. So is a link
 * opened, and so is the one-time code asked for a browser ({@see FrontendCodes}).
 */
abstract class FrontendSecondFactorStepTestCase extends FirstPartyTestCase
{
    /** The path that begins the step. */
    protected const string BEGIN = '/api/v1/frontendSignIns/secondFactorSteps';

    /** The path that answers the step. */
    protected const string ANSWER = '/api/v1/frontendSignIns/secondFactorAnswers';

    /** The password the people of these tests sign in with. */
    protected const string PASSWORD = 'a password long enough for any account';

    /** The address the frontend's own connection comes from. */
    protected const string FRONTEND_CONNECTION = '2001:db8:98::1';

    protected MemoryLogger $log;

    protected SecondFactorService $factors;

    protected Google2FA $codes;

    /** @var array<string, list<int>> The time steps each app's codes were drawn for, by secret. */
    private array $stepsUsed = [];

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $this->log);
        // The app's codes are made and checked at one time step, the one the test began in, as a phone and the
        // server would agree on, so a code drawn for a step is not gone stale when the machine's own clock
        // crosses into the next one. Moving the test's time moves no code, as it never moved the machine's.
        $this->codes = new ClockedAppCodes(new StoppedClock($this->app->make(ClockInterface::class)->now()));
        $this->app->instance(AuthenticatorCodes::class, new TwoFactorAuthenticationProvider($this->codes));
        $this->app->instance(Google2FA::class, $this->codes);
        // What the run's first test made holds the announcer, the settings and the log that were bound then.
        foreach ([
            SecondFactorService::class, SecondFactorStates::class, SecondFactorCheckService::class, SecondFactorChecks::class, WrongAnswers::class,
            SessionRolePowers::class, RolePowers::class, PermissionFunction::class, PermissionAnswer::class,
        ] as $holds) {
            $this->app->forgetInstance($holds);
        }
        $this->factors = $this->app->make(SecondFactorService::class);
    }

    /**
     * Begin the step, as the frontend calls it.
     *
     * @param  ?string  $handle  The browser's handle; null to state none.
     * @param  string  $step  `signIn` or `link`.
     * @return TestResponse<Response>
     */
    protected function begin(?string $handle, string $step = 'signIn'): TestResponse
    {
        return $this->callOperation('POST', self::BEGIN, ['step' => $step], $this->frontend->headers($handle));
    }

    /**
     * Answer the step, as the frontend calls it.
     *
     * @param  ?string  $handle  The browser's handle; null to state none.
     * @param  string  $way  The way answered with.
     * @param  string  $answer  The answer.
     * @param  string  $step  `signIn` or `link`.
     * @return TestResponse<Response>
     */
    protected function answer(?string $handle, string $way, #[\SensitiveParameter] string $answer, string $step = 'signIn'): TestResponse
    {
        return $this->callOperation('POST', self::ANSWER, ['step' => $step, 'way' => $way, 'answer' => $answer], $this->frontend->headers($handle));
    }

    /**
     * A person with a sign-in address, a password and an authenticator app: its secret and their recovery codes.
     *
     * @param  ?Person  $person  The person; a new one with a sign-in when null.
     * @return array{person: Person, secret: string, recoveryCodes: list<string>}
     */
    protected function withAuthenticator(?Person $person = null): array
    {
        $person ??= $this->people->withSignIn();
        $this->app->make(Passwords::class)->set($person, self::PASSWORD);
        $secret = $this->factors->newAuthenticator($person)->secret;
        $this->stepsUsed[$secret] = [(int) $this->codes->getTimestamp()];
        $setUp = $this->factors->setUpAuthenticator($person, 'Phone', $secret, $this->codes->oathTotp($secret, $this->stepsUsed[$secret][0]));
        $this->assertInstanceOf(FactorSetUp::class, $setUp);

        return ['person' => $person, 'secret' => $secret, 'recoveryCodes' => $setUp->recoveryCodes];
    }

    /**
     * Register a passkey for a person, at an address: a frontend's origin, or null for the server's own.
     *
     * @param  Person  $person  The person.
     * @param  ?string  $origin  The frontend's origin the passkey is made at; null for the server's pages.
     * @return array{device: SoftwareAuthenticator, recoveryCodes: list<string>}
     */
    protected function passkeyAt(Person $person, ?string $origin): array
    {
        $request = Request::create('/', 'POST');
        if ($origin !== null) {
            $request->attributes->set(FirstPartyCall::ORIGIN_ATTRIBUTE, $origin);
        }
        $this->app->instance('request', $request);
        $device = new SoftwareAuthenticator($origin ?? rtrim((string) config('app.url'), '/'));
        $registration = $this->factors->beginPasskey($person);
        $setUp = $this->factors->registerPasskey($person, 'Security key', $registration->kept, $device->register($registration->forBrowser));
        $this->assertInstanceOf(FactorSetUp::class, $setUp);

        return ['device' => $device, 'recoveryCodes' => $setUp->recoveryCodes];
    }

    /**
     * A code the app makes from the secret that no earlier code of this test was, for a time step the
     * checker takes now.
     *
     * @param  string  $secret  The app's secret.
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
        for ($candidate = 100000; ; $candidate++) {
            $code = str_pad((string) $candidate, 6, '0', STR_PAD_LEFT);
            if (! in_array($code, $right, true)) {
                return $code;
            }
        }
    }

    /**
     * A new browser whose password was right for a person who has a second factor, through the frontend:
     * its handle, its sign-in waiting at the step.
     *
     * @param  Person  $person  The person.
     */
    protected function passwordGiven(Person $person): string
    {
        $address = $this->addressOf($person);
        [$handle, $outcome] = $this->inBrowser(null, fn (Request $request): SignInOutcome|Refusal|Response => $this->app->make(SignInFlows::class)->byPassword($request, $address, self::PASSWORD));
        $this->assertInstanceOf(SignInOutcome::class, $outcome);
        $this->assertSame(FrontendSignInState::SecondFactorNeeded, $outcome->state);

        return $handle;
    }

    /**
     * A new browser that opened a person's set-up or reset link through the frontend: its handle.
     *
     * @param  Person  $person  The person.
     * @param  string  $type  `setUp` or `reset`.
     */
    protected function linkOpened(Person $person, string $type = 'reset'): string
    {
        $path = $this->app->make(SignInPagesFixture::class)->link($this->addressOf($person), $type);
        parse_str((string) parse_url($path, PHP_URL_QUERY), $query);
        $secret = $query['secret'] ?? null;
        $this->assertIsString($secret, 'The link carries its secret.');
        [$handle, $opened] = $this->inBrowser(null, fn (Request $request): LinkOpened|Refusal => $this->app->make(SignInFlows::class)->openLink($request, $secret, LinkType::SetUp, LinkType::Reset));
        $this->assertInstanceOf(LinkOpened::class, $opened);

        return $handle;
    }

    /**
     * The one-time code asked for the browser a handle names, for the frontend's own client, as the
     * operation that issues it asks.
     *
     * @param  string  $handle  The browser's handle.
     */
    protected function codeFor(string $handle): IssuedSignInCode|Refusal
    {
        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');

        return $this->inBrowser($handle, fn (): IssuedSignInCode|Refusal => $this->app->make(FrontendCodes::class)->issue($this->frontend->client, $this->frontend->origin.'/signIn/return', $challenge))[1];
    }

    /**
     * Run something on the browser's session a handle names, opened through the frontend's key, with the
     * facts the first-party step leaves on a request; as a request of its own.
     *
     * @template T
     *
     * @param  ?string  $handle  The browser's handle; null for a new browser.
     * @param  \Closure(Request): T  $act  What the call does.
     * @return array{0: string, 1: T} The handle the browser keeps after it, and what was done.
     */
    protected function inBrowser(?string $handle, \Closure $act): array
    {
        Once::flush();
        $this->app->make('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app->make('auth')->forgetGuards();
        $this->app->forgetInstance('auth.driver');
        $request = Request::create('/api/v1/frontendSignIns', 'POST', server: ['REMOTE_ADDR' => self::FRONTEND_CONNECTION]);
        if ($handle !== null) {
            $request->headers->set(FirstPartyCall::HANDLE_HEADER, $handle);
        }
        $request->attributes->set(FirstPartyCall::ORIGIN_ATTRIBUTE, $this->frontend->origin);
        (new AddressFacts(self::FRONTEND_CONNECTION, '203.0.113.40', AddressVoucher::FrontendKey, $this->frontend->key->publicId()))->keepOn($request);
        (new Caller(CredentialType::IntegrationKey, integrationKeyId: $this->frontend->key->publicId()))->keepOn($request);
        $this->app->instance('request', $request);
        $done = null;
        $answer = $this->app->make(BrowserSessions::class)->run($request, $this->frontend->key->publicId(), static function (Request $request) use ($act, &$done): Response {
            $done = $act($request);

            return new Response('', 204);
        });
        $kept = $answer->headers->get(FirstPartyCall::HANDLE_HEADER);
        $this->assertIsString($kept, 'The session start answers the handle: '.$answer->getContent());

        /** @var T $done */
        return [$kept, $done];
    }

    /**
     * The person's sign-in address.
     *
     * @param  Person  $person  The person.
     */
    protected function addressOf(Person $person): string
    {
        $address = DB::table('contact_points')->where('person_id', $person->id)->where('for_sign_in', true)->value('value');
        $this->assertIsString($address);

        return $address;
    }

    /**
     * The person's browsers' sign-in sessions that have not ended, newest last, read afresh each time.
     *
     * @phpstan-impure
     *
     * @param  Person  $person  The person.
     * @return list<SignInSession>
     */
    protected function sessionsOf(Person $person): array
    {
        return array_values((new SignInSession)->newQuery()->where('person_id', $person->id)->where('type', SignInSessionType::Browser->value)
            ->whereNull('ended_at')->orderBy('id')->get()->all());
    }
}
