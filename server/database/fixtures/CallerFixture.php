<?php

declare(strict_types=1);

namespace Database\Fixtures;

use App\Contracts\RandomSource;
use App\Contracts\SignIn\SignInSessions;
use App\Enums\Catalogue\TokenScope;
use App\Enums\SignIn\SignInFactor;
use App\Models\People\Person;
use App\Models\SignIn\Client;
use App\Models\SignIn\SignInSession;
use App\Services\SignIn\ClientService;
use App\Services\SignIn\PersonalTokenService;
use App\Services\SignIn\SigningKeys;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\ServerRequest;
use Laravel\Passport\Bridge\User;
use League\OAuth2\Server\AuthorizationServer;
use Psr\Container\ContainerInterface;

/**
 * Callers for tests, for other parts' tests and for the browser stage (docs/codingStandards.md, Tests):
 * a person signed in with a token, a person with a personal token, an admin who has just given a second
 * factor, and a registered client with its secret. Built through the sign-in part's services and
 * Passport's own authorization server, as a browser and a client would: the session is started as the
 * sign-in pages start it, and its token comes from the authorization code flow with PKCE, at the two
 * steps the OAuth addresses take, never written as rows.
 *
 * The caller sets who is acting, as with {@see PersonFixture}. A token signing pair is made first where
 * none is in place, so the fixture works on a database no install has run on. What a person holds (a
 * role) is the permissions part's, and its own fixture gives it.
 */
final readonly class CallerFixture
{
    /** The address a fixture's session is made from: a documentation address, never a real one. */
    public const string ADDRESS = '192.0.2.10';

    /** The device a fixture's session names. */
    public const string DEVICE = 'Sample browser on a sample computer';

    /**
     * @param  PersonFixture  $people  Makes the people.
     * @param  SignInSessions  $sessions  Starts and proves sessions.
     * @param  ClientService  $clients  Registers clients.
     * @param  PersonalTokenService  $personalTokens  Makes personal tokens.
     * @param  SigningKeys  $keys  Makes the signing pair where none is in place.
     * @param  ContainerInterface  $container  Makes Passport's authorization server once the pair is in place.
     * @param  RandomSource  $random  Each code verifier and state.
     */
    public function __construct(
        private PersonFixture $people,
        private SignInSessions $sessions,
        private ClientService $clients,
        private PersonalTokenService $personalTokens,
        private SigningKeys $keys,
        private ContainerInterface $container,
        private RandomSource $random,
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
     * A person signed in at the sign-in pages with their password, and a token a client got for them.
     *
     * @param  ?Person  $person  Who signs in; a new person with a sign-in when null.
     * @param  ?array{client: Client, secret: string, returnAddress: string}  $client  The client; a new one when null.
     * @return array{person: Person, session: SignInSession, client: Client, secret: string, token: string, refreshToken: string, headers: array<string, string>}
     */
    public function signedIn(?Person $person = null, ?array $client = null): array
    {
        $person ??= $this->people->withSignIn();
        $client ??= $this->client();
        $session = $this->sessions->start($person, SignInFactor::Password, self::DEVICE, self::ADDRESS);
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
     * An admin signed in who has just given a second factor, so a role's powers are live in the session.
     *
     * @return array{person: Person, session: SignInSession, client: Client, secret: string, token: string, refreshToken: string, headers: array<string, string>}
     */
    public function admin(): array
    {
        $signedIn = $this->signedIn();
        $this->sessions->prove($signedIn['session'], SignInFactor::AuthenticatorCode);

        return $signedIn;
    }

    /**
     * A person with a personal token.
     *
     * @param  ?Person  $person  Whose it is; a new person with a sign-in when null.
     * @return array{person: Person, session: SignInSession, token: string, headers: array<string, string>}
     */
    public function withPersonalToken(?Person $person = null): array
    {
        $person ??= $this->people->withSignIn();
        $this->ensureKeys();
        $made = $this->personalTokens->make($person, 'Sample script '.$this->tail(), self::ADDRESS);

        return ['person' => $person, 'session' => $made->session, 'token' => $made->token, 'headers' => ['Authorization' => 'Bearer '.$made->token]];
    }

    /**
     * The one-time code the authorization address would send back for a signed-in browser, with PKCE.
     *
     * @param  SignInSession  $session  The browser's session.
     * @param  array{client: Client, secret: string, returnAddress: string}  $client  The client.
     * @return array{code: string, verifier: string} The code and the verifier its challenge was made from.
     */
    public function authorize(SignInSession $session, array $client): array
    {
        $server = $this->server();
        $verifier = $this->tail(48);
        $challenge = rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
        $state = $this->tail();
        $request = (new ServerRequest('GET', '/oauth/authorize'))->withQueryParams([
            'response_type' => 'code',
            'client_id' => $client['client']->public_id,
            'redirect_uri' => $client['returnAddress'],
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'state' => $state,
            'scope' => TokenScope::Everything->value,
        ]);
        $authorization = $server->validateAuthorizationRequest($request);
        $subject = $session->public_id;
        if ($subject === '') {
            throw new \LogicException('A sign-in session has a public id once it is saved.');
        }
        $authorization->setUser(new User($subject));
        $authorization->setAuthorizationApproved(true);
        $location = $server->completeAuthorizationRequest($authorization, new Response)->getHeaderLine('Location');
        parse_str((string) parse_url($location, PHP_URL_QUERY), $query);
        if (! is_string($query['code'] ?? null) || ($query['state'] ?? null) !== $state) {
            throw new \LogicException('The authorization address gave back no code for the sample client.');
        }

        return ['code' => $query['code'], 'verifier' => $verifier];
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
