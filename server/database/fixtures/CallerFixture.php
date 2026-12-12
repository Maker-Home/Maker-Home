<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Contracts\SecondFactor\SecondFactorChecks;
use App\Contracts\SignIn\SecondFactorStep;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Enums\Catalogue\TokenScope;
use App\Enums\CredentialType;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Models\SignIn\SignInSession;
use App\Services\SecondFactor\SecondFactorService;
use App\Services\SignIn\ClientService;
use App\Services\SignIn\FrontendCodes;
use App\Services\SignIn\PersonalTokenService;
use App\Services\SignIn\SigningKeys;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\SignInPages\SignInInProgress;
use Carbon\CarbonImmutable;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\ServerRequest;
use League\OAuth2\Server\AuthorizationServer;
use PragmaRX\Google2FA\Google2FA;
use Psr\Clock\ClockInterface;
use Psr\Container\ContainerInterface;

/**
 * Callers for tests, for other parts' tests and for the browser stage (docs/codingStandards.md, Tests):
 * a person signed in with a token, a person with a personal token, a caller for a test's own caller
 * identifier, and a registered client with its secret. Built through the sign-in part's services and
 * Passport's own authorization server, as a browser and a client would: the session is started as the
 * sign-in pages start it, and its token comes from the authorization code flow with PKCE, never written
 * as rows: the code from the sign-in part's service for a browser's code ({@see FrontendCodes}), which
 * makes the library's own two calls as the authorization address does, and the exchange at the token
 * address's own step.
 *
 * A browser's session is one in which a second factor was just proven, unless the test asks for one
 * without, so a caller who holds a role has its powers (SEC-21): the person is given an authenticator app
 * through the second factor part's own service, the first time, and signs in as the sign-in pages sign
 * them in: the password begins the sign-in, a code the app makes is checked for the person through the
 * same checks the pages call, and the step after the first factor starts the session with both factors
 * ({@see SecondFactorStep::finishSignIn()}), so no session ever stands on the password alone for them.
 * Proving again in a live session goes through the same checks, which record the reauthentication on it. An app's
 * code is good once, so each reauthentication uses the code of a time step the fixture has not used for that app,
 * the next one at the latest, which the checker still accepts; past that, or once the app is gone, a new
 * app is set up. No code the fixture sends is ever a wrong one, and a right one clears the count, so
 * nothing counts against the person's limit. A check runs outside any transaction, so neither does the
 * fixture's sign-in.
 *
 * The caller sets who is acting, as with {@see PersonFixture}. A token signing pair is made first where
 * none is in place, so the fixture works on a database no install has run on. What a person holds (a
 * role) is the permissions part's, and its own fixture gives it.
 */
final class CallerFixture
{
    /** The address a fixture's session is made from: a documentation address, never a real one. */
    public const string ADDRESS = '192.0.2.10';

    /** The device a fixture's session names. */
    public const string DEVICE = 'Sample browser on a sample computer';

    /** What the fixture calls the authenticator app it sets up. */
    public const string AUTHENTICATOR_NAME = 'Sample phone';

    /** @var array<int, array{id: string, secret: string, step: int, sent: list<string>}> The app the fixture set up for each person, by row key, with the last time step whose code it used and every code it sent. */
    private array $apps = [];

    /**
     * @param  PersonFixture  $people  Makes the people.
     * @param  SignInSessionRepository  $sessions  Starts and proves sessions.
     * @param  ClientService  $clients  Registers clients.
     * @param  PersonalTokenService  $personalTokens  Makes personal tokens.
     * @param  SigningKeys  $keys  Makes the signing pair where none is in place.
     * @param  ContainerInterface  $container  Makes Passport's authorization server, and the service for a browser's code, once the pair is in place.
     * @param  RandomSource  $random  Each code verifier.
     * @param  SecondFactorService  $factors  Sets an authenticator app up.
     * @param  SecondFactorChecks  $checks  Checks its code, as the sign-in pages do.
     * @param  Google2FA  $codes  The code an app shows now, as the person's phone works it out.
     * @param  SecondFactorStep  $step  Starts a session with both factors.
     * @param  ClockInterface  $clock  When the password was proven.
     */
    public function __construct(
        private readonly PersonFixture $people,
        private readonly SignInSessionRepository $sessions,
        private readonly ClientService $clients,
        private readonly PersonalTokenService $personalTokens,
        private readonly SigningKeys $keys,
        private readonly ContainerInterface $container,
        private readonly RandomSource $random,
        private readonly SecondFactorService $factors,
        private readonly SecondFactorChecks $checks,
        private readonly Google2FA $codes,
        private readonly SecondFactorStep $step,
        private readonly ClockInterface $clock,
    ) {}

    /**
     * A registered client with one return address of its own, and its secret.
     *
     * @return array{client: Client, secret: string, returnAddress: string}
     */
    public function client(): array
    {
        $returnAddress = 'https://client-'.$this->tail().'.example.org/signedIn';
        $registered = $this->clients->register('Sample client '.$this->tail(), [$returnAddress]);

        return ['client' => $registered->client, 'secret' => $registered->secret, 'returnAddress' => $returnAddress];
    }

    /**
     * A person signed in at the sign-in pages with their password and, unless asked otherwise, a second
     * factor just proven, and a token a client got for them.
     *
     * @param  ?Person  $person  Who signs in; a new person with a sign-in when null.
     * @param  ?array{client: Client, secret: string, returnAddress: string}  $client  The client; a new one when null.
     * @param  bool  $secondFactor  Whether a second factor is proven in the session.
     * @return array{person: Person, session: SignInSession, client: Client, secret: string, token: string, refreshToken: string, headers: array<string, string>}
     */
    public function signedIn(?Person $person = null, ?array $client = null, bool $secondFactor = true): array
    {
        $person ??= $this->people->withSignIn();
        $client ??= $this->client();
        $session = $this->browserSession($person, $secondFactor);
        $code = $this->authorize($session, $client);
        $tokens = $this->exchange($client, $code);

        return [
            'person' => $person,
            'session' => $session,
            'client' => $client['client'],
            'secret' => $client['secret'],
            'token' => $tokens['access_token'],
            'refreshToken' => $tokens['refresh_token'],
            'headers' => ['Authorization' => 'Bearer '.$tokens['access_token']],
        ];
    }

    /**
     * A person signed in who has just given a second factor, so a role's powers are live in the session.
     *
     * @param  ?Person  $person  Who signs in, holding their roles; a new person with a sign-in when null.
     * @return array{person: Person, session: SignInSession, client: Client, secret: string, token: string, refreshToken: string, headers: array<string, string>}
     */
    public function admin(?Person $person = null): array
    {
        return $this->signedIn($person);
    }

    /**
     * A caller for a test that names its own callers by token: a person signed in at the sign-in pages,
     * with a second factor just proven unless asked otherwise.
     *
     * @param  Person  $person  The person.
     * @param  TokenScope  $scope  The token's scope.
     * @param  bool  $secondFactor  Whether a second factor is proven in a browser's session.
     */
    public function caller(Person $person, TokenScope $scope = TokenScope::Everything, bool $secondFactor = true): Caller
    {
        return new Caller(CredentialType::Token, $person->publicId(), $this->browserSession($person, $secondFactor)->publicId(), [$scope]);
    }

    /**
     * A caller for a test that names its own callers by token: a person with a personal token made for them
     * now, which carries the scope its session's type issues.
     *
     * @param  Person  $person  The person.
     */
    public function personalTokenCaller(Person $person): Caller
    {
        $this->ensureKeys();
        $session = $this->personalTokens->make($person, 'Sample script '.$this->tail(), self::ADDRESS)->session;

        return new Caller(CredentialType::PersonalToken, $person->publicId(), $session->publicId(), [TokenScope::Everything]);
    }

    /**
     * Prove a second factor in a browser's session now, through the checks the sign-in pages call: a code
     * of the app the fixture set up for the person, setting one up where it has none.
     *
     * @param  SignInSession  $session  A browser's live session.
     *
     * @throws \LogicException When the code is refused.
     */
    public function proveSecondFactor(SignInSession $session): SignInSession
    {
        $proven = $this->checks->checkCode($session, $this->nextCode($session->signedInPerson()));
        if ($proven !== true) {
            throw new \LogicException('The code of the fixture\'s authenticator app was refused: '.$proven->devMessage);
        }

        return $session;
    }

    /**
     * A person with a personal token.
     *
     * @param  ?Person  $person  Whose it is; a new person with a sign-in when null.
     * @param  list<TokenScope>  $scopes  What it may do: everything, or entries of the choice as they are kept.
     * @return array{person: Person, session: SignInSession, token: string, headers: array<string, string>}
     */
    public function withPersonalToken(?Person $person = null, array $scopes = [TokenScope::Everything]): array
    {
        $person ??= $this->people->withSignIn();
        $this->ensureKeys();
        $made = $this->personalTokens->make($person, 'Sample script '.$this->tail(), self::ADDRESS, $scopes);

        return ['person' => $person, 'session' => $made->session, 'token' => $made->token, 'headers' => ['Authorization' => 'Bearer '.$made->token]];
    }

    /**
     * The one-time code the authorization address would send back for a signed-in browser, with PKCE,
     * issued by the sign-in part's own service for a browser's code ({@see FrontendCodes}).
     *
     * @param  SignInSession  $session  The browser's session.
     * @param  array{client: Client, secret: string, returnAddress: string}  $client  The client.
     * @return array{code: string, verifier: string} The code and the verifier its challenge was made from.
     *
     * @throws \LogicException When no code is issued.
     */
    public function authorize(SignInSession $session, array $client): array
    {
        $verifier = $this->tail(48);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $issued = $this->codes()->issueFor($session, $client['client'], $client['returnAddress'], $challenge);
        if ($issued instanceof Refusal) {
            throw new \LogicException('No code was issued for the sample client: '.$issued->devMessage);
        }

        return ['code' => $issued->code, 'verifier' => $verifier];
    }

    /**
     * Exchange a code at the token address, as the client would.
     *
     * @param  array{client: Client, secret: string, returnAddress: string}  $client  The client.
     * @param  array{code: string, verifier: string}  $code  The code and its verifier.
     * @return array{access_token: string, refresh_token: string}
     */
    public function exchange(array $client, array $code): array
    {
        $request = (new ServerRequest('POST', '/oauth/token'))->withParsedBody([
            'grant_type' => 'authorization_code',
            'client_id' => $client['client']->public_id,
            'client_secret' => $client['secret'],
            'redirect_uri' => $client['returnAddress'],
            'code' => $code['code'],
            'code_verifier' => $code['verifier'],
        ]);
        $answer = json_decode((string) $this->server()->respondToAccessTokenRequest($request, (new HttpFactory)->createResponse())->getBody(), true);
        if (! is_array($answer) || ! is_string($answer['access_token'] ?? null) || ! is_string($answer['refresh_token'] ?? null)) {
            throw new \LogicException('The token address gave no token for the sample client.');
        }

        return ['access_token' => $answer['access_token'], 'refresh_token' => $answer['refresh_token']];
    }

    /**
     * A browser's session started with the person's password, with a second factor proven when asked.
     *
     * @param  Person  $person  The person.
     * @param  bool  $secondFactor  Whether a second factor is proven.
     */
    private function browserSession(Person $person, bool $secondFactor): SignInSession
    {
        if (! $secondFactor) {
            return $this->sessions->start($person, SignInFactor::Password, self::DEVICE, self::ADDRESS);
        }
        $code = $this->nextCode($person);
        $signIn = new SignInInProgress($person->publicId(), SignInFactor::Password, CarbonImmutable::instance($this->clock->now())->utc());
        $checked = $this->checks->checkCode($person, $code);
        $session = $checked === true ? $this->step->finishSignIn($signIn, SignInFactor::AuthenticatorCode, self::DEVICE, self::ADDRESS) : $checked;
        if ($session instanceof Refusal) {
            throw new \LogicException('The fixture\'s sign-in with an authenticator app was refused: '.$session->devMessage);
        }

        return $session;
    }

    /**
     * A code of the app the fixture set up for the person that it has not sent before, setting one up
     * where it has none.
     *
     * @param  Person  $person  The person.
     */
    private function nextCode(Person $person): string
    {
        $now = (int) $this->codes->getTimestamp();
        $app = $this->apps[$person->id] ?? null;
        if ($app === null || $app['step'] > $now || $this->factors->findAuthenticator($person, $app['id']) === null) {
            $app = $this->newAuthenticator($person, $now);
        }
        // Each code is good once, and an app's code for one time step is now and then the same six digits as
        // its code for another, so a code the app sent before, its set-up's among them, is refused as used:
        // the fixture then sets up another app, as a person would scan a new one.
        while (in_array($code = $this->codes->oathTotp($app['secret'], max($now, $app['step'] + 1)), $app['sent'], true)) {
            $app = $this->newAuthenticator($person, $now);
        }
        $this->apps[$person->id] = ['id' => $app['id'], 'secret' => $app['secret'], 'step' => max($now, $app['step'] + 1), 'sent' => [...$app['sent'], $code]];

        return $code;
    }

    /**
     * Set an authenticator app up for a person, as the sign-in pages do, with the code of the time step
     * now.
     *
     * @param  Person  $person  The person.
     * @param  int  $now  The time step now.
     * @return array{id: string, secret: string, step: int, sent: list<string>} The app, with its set-up's code as sent.
     *
     * @throws \LogicException When the app is refused.
     */
    private function newAuthenticator(Person $person, int $now): array
    {
        $secret = $this->factors->newAuthenticator($person)->secret;
        $setUp = $this->factors->setUpAuthenticator($person, self::AUTHENTICATOR_NAME, $secret, $this->codes->oathTotp($secret, $now));
        if ($setUp instanceof Refusal) {
            throw new \LogicException('The fixture\'s authenticator app was refused: '.$setUp->devMessage);
        }

        return ['id' => $setUp->id->value, 'secret' => $secret, 'step' => $now, 'sent' => [$this->codes->oathTotp($secret, $now)]];
    }

    /**
     * Passport's authorization server, once a signing pair is in place.
     */
    private function server(): AuthorizationServer
    {
        $this->ensureKeys();
        $server = $this->container->get(AuthorizationServer::class);
        if (! $server instanceof AuthorizationServer) {
            throw new \LogicException('The container gave no authorization server.');
        }

        return $server;
    }

    /**
     * The sign-in part's service for a browser's code, once a signing pair is in place.
     */
    private function codes(): FrontendCodes
    {
        $this->ensureKeys();
        $codes = $this->container->get(FrontendCodes::class);
        if (! $codes instanceof FrontendCodes) {
            throw new \LogicException('The container gave no service for a browser\'s code.');
        }

        return $codes;
    }

    /**
     * Make a signing pair where none is in place.
     */
    private function ensureKeys(): void
    {
        if (! $this->keys->exist()) {
            $this->keys->make();
        }
    }

    /**
     * A random tail of letters and digits, so what one test makes never meets another's.
     *
     * @param  int  $length  How many characters.
     */
    private function tail(int $length = 16): string
    {
        $alphabet = 'abcdefghijklmnopqrstuvwxyz0123456789';
        $tail = '';
        for ($i = 0; $i < $length; $i++) {
            $tail .= $alphabet[$this->random->integer(0, strlen($alphabet) - 1)];
        }

        return $tail;
    }
}
