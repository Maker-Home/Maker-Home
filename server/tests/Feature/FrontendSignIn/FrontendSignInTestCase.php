<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

use App\Contracts\PermissionAnswer;
use App\Contracts\Permissions\RolePowers;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\EnvironmentName;
use App\Models\People\Person;
use App\Models\SignIn\SignInSession;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\Permissions\PermissionFunction;
use App\Services\RateLimits\TrustedCallerAddress;
use App\Services\SecondFactor\SessionRolePowers;
use App\Services\SignIn\ClientService;
use App\Services\SignIn\SignInSessionService;
use App\Support\Database\RuntimeEnvironment;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\RateLimits\RateLimitSettings;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Feature\SecondFactorPages\SecondFactorPagesTestCase;
use Tests\Support\FirstParty\MarkedFrontend;
use Tests\Support\FirstParty\MarkedFrontends;

/**
 * The base of the frontendSignIn tag's integration tests: its operations through the whole kernel, called
 * as a first-party frontend calls them, with a marked key of the test's own that names a client of its
 * own, on the database session store production uses. Each call is a request of its own, as in a new
 * process: the session store and the guards start afresh and find the browser only by the handle the call
 * states. The browser's address is the one the frontend states for it.
 *
 * It stands on the sign-in pages' test case for the person with a password, the second factor and the
 * search for a secret, and makes its frontend as the first-party step's own test support does, keeping
 * the client's secret as well, which the exchange at the token address asks for.
 */
abstract class FrontendSignInTestCase extends SecondFactorPagesTestCase
{
    protected const string PASSWORDS = '/api/v1/frontendSignIns/passwords';

    protected const string CODES = '/api/v1/frontendSignIns/codes';

    protected const string SIGN_OUTS = '/api/v1/frontendSignIns/signOuts';

    protected MarkedFrontend $frontend;

    /** The secret of the frontend's client, for the exchange at the token address. */
    protected string $clientSecret;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->settings->set(RateLimitSettings::perSource(RateLimitClass::SignIn), 1000);
        [$this->frontend, $this->clientSecret] = $this->newFrontend();
    }

    /**
     * Call an operation as a request of its own, the browser's session and the guards made afresh.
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
        $this->app->make('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $this->app->make('auth')->forgetGuards();
        $this->app->forgetInstance('auth.driver');

        return parent::callOperation($method, $uri, $body, $headers);
    }

    /**
     * The headers of a call through the frontend: its key, the browser's address as it states it, its
     * own address and, where one is given, the browser's handle; and any header given beside.
     *
     * @param  ?string  $handle  The browser's handle; null to state none.
     * @param  array<string, string>  $more  More headers, or replacements.
     * @return array<string, string>
     */
    protected function through(?string $handle = null, array $more = []): array
    {
        return $this->frontend->headers($handle, [TrustedCallerAddress::STATED_ADDRESS_HEADER => $this->browserAddress, ...$more]);
    }

    /**
     * Sign in with a password through the operation.
     *
     * @param  string  $address  The address typed.
     * @param  string  $password  The password typed.
     * @param  ?string  $handle  The browser's handle; null for a browser that has none yet.
     * @param  array<string, string>  $more  More headers, or replacements.
     * @return TestResponse<Response>
     */
    protected function signIn(string $address, string $password = self::PASSWORD, ?string $handle = null, array $more = []): TestResponse
    {
        return $this->callOperation('POST', self::PASSWORDS, ['address' => $address, 'password' => $password], $this->through($handle, $more));
    }

    /**
     * Ask for the browser's one-time code, with a challenge made from a new verifier.
     *
     * @param  string  $handle  The browser's handle.
     * @param  ?string  $returnAddress  The return address; the frontend's own when null.
     * @return array{response: TestResponse<Response>, verifier: string}
     */
    protected function askCode(string $handle, ?string $returnAddress = null): array
    {
        $verifier = Str::random(64);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $response = $this->callOperation('POST', self::CODES, [
            'redirectUri' => $returnAddress ?? $this->returnAddress(),
            'codeChallenge' => $challenge,
        ], $this->through($handle));

        return ['response' => $response, 'verifier' => $verifier];
    }

    /**
     * Exchange a code at the token address, as the frontend does.
     *
     * @param  string  $code  The code.
     * @param  string  $verifier  The verifier its challenge was made from.
     * @return TestResponse<Response>
     */
    protected function exchange(string $code, string $verifier): TestResponse
    {
        return $this->tokenAddress([
            'grant_type' => 'authorization_code',
            'client_id' => $this->frontend->client->public_id,
            'client_secret' => $this->clientSecret,
            'redirect_uri' => $this->returnAddress(),
            'code' => $code,
            'code_verifier' => $verifier,
        ]);
    }

    /**
     * Sign the browser out through the operation.
     *
     * @param  ?string  $handle  The browser's handle.
     * @return TestResponse<Response>
     */
    protected function signOut(?string $handle): TestResponse
    {
        return $this->callOperation('POST', self::SIGN_OUTS, headers: $this->through($handle));
    }

    /**
     * A browser's session opened through the frontend's key and not signed in: its handle.
     */
    protected function newHandle(): string
    {
        return $this->app->make(MarkedFrontends::class)->handle($this->frontend);
    }

    /**
     * The handle an answer gives the browser.
     *
     * @param  TestResponse<Response>  $response  The answer.
     */
    protected function handleOf(TestResponse $response): string
    {
        $handle = $response->headers->get(FirstPartyCall::HANDLE_HEADER);
        $this->assertIsString($handle, 'The answer carries the browser\'s handle.');

        return $handle;
    }

    /**
     * A person with a password, signed in through the operation: the browser's handle and the session.
     *
     * @param  ?Person  $person  The person; a new one with a sign-in when null.
     * @return array{person: Person, handle: string, session: SignInSession}
     */
    protected function signedIn(?Person $person = null): array
    {
        $person ??= $this->people->withSignIn();
        $this->givePassword($person);
        $answer = $this->signIn($this->addressOf($person));
        $answer->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $sessions = $this->openSessionsOf($person);
        $this->assertNotSame([], $sessions);

        return ['person' => $person, 'handle' => $this->handleOf($answer), 'session' => $sessions[count($sessions) - 1]];
    }

    /**
     * The return address of the frontend's client.
     */
    protected function returnAddress(): string
    {
        return $this->frontend->origin.'/signIn/return';
    }

    /**
     * Run what follows as though in an environment: the services that hold the environment, and those
     * that hold them, are made afresh, as a process started there would make them.
     *
     * @param  EnvironmentName  $name  The environment.
     */
    protected function inEnvironment(EnvironmentName $name): void
    {
        $this->app->instance(RuntimeEnvironment::class, new RuntimeEnvironment($name));
        foreach ([SignInSessionService::class, SignInSessions::class, SessionRolePowers::class, RolePowers::class, PermissionFunction::class, PermissionAnswer::class] as $holds) {
            $this->app->forgetInstance($holds);
        }
    }

    /**
     * The person's token for the browser's code, exchanged as the frontend exchanges it: the headers of a
     * call made with it.
     *
     * @param  string  $handle  The signed-in browser's handle.
     * @return array<string, string>
     */
    protected function tokenFor(string $handle): array
    {
        $asked = $this->askCode($handle);
        $asked['response']->assertStatus(200);
        $token = $this->exchange((string) $asked['response']->json('code'), $asked['verifier']);
        $token->assertStatus(200);

        return ['Authorization' => 'Bearer '.$token->json('access_token')];
    }

    /**
     * A new frontend made as the first-party step's test support makes one: a client with one return
     * address on a host of its own, and a frontend's key that holds the mark and names it.
     *
     * @return array{0: MarkedFrontend, 1: string} The frontend, and its client's secret.
     */
    protected function newFrontend(): array
    {
        $tail = strtolower(Str::random(10));
        $origin = 'https://frontend-'.$tail.'.example.org';
        $registered = $this->app->make(ClientService::class)->register('Frontend '.$tail, [$origin.'/signIn/return']);
        $made = $this->app->make(IntegrationKeyService::class)->make(
            'Frontend '.$tail,
            [Permission::SystemCallerAddressState, Permission::SystemSignInPass],
            null,
            null,
            $this->people->person(40)->publicId(),
            $registered->client->public_id,
        );

        return [new MarkedFrontend($registered->client, $made->key, $made->text->text(), $origin), $registered->secret];
    }

    /**
     * What a caller sees of an answer: its status, its body and the wait it names.
     *
     * @param  TestResponse<Response>  $response  The answer.
     * @return array{status: int, body: mixed, retryAfter: ?string}
     */
    protected function seen(TestResponse $response): array
    {
        return ['status' => $response->getStatusCode(), 'body' => $response->json(), 'retryAfter' => $response->headers->get('Retry-After')];
    }
}
