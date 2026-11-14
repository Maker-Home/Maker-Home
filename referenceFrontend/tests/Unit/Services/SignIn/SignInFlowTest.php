<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SignIn;

use App\ApiClient\ApiClient;
use App\Enums\SignInRefusal;
use App\Services\SignIn\SignInFlow;
use App\Support\SignIn\PendingSignIn;
use App\Support\SignIn\TokenGrant;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeApiTransport;
use Tests\Support\FakeAuthorizationServer;
use Tests\Support\FixedRandomSource;
use Tests\Support\MemoryLogger;
use Tests\Support\MemorySignInStore;

final class SignInFlowTest extends TestCase
{
    private const string RETURN_ADDRESS = 'https://frontend.example/signIn/return';

    private MemorySignInStore $store;

    private MemoryLogger $log;

    public function test_starting_keeps_the_secret_and_the_state_and_answers_where_to_send_the_browser(): void
    {
        $server = new FakeAuthorizationServer;

        $address = $this->flow($server)->start(self::RETURN_ADDRESS, '/portal/badge');

        $pending = $this->store->pending();
        $this->assertNotNull($pending);
        $this->assertSame('/portal/badge', $pending->returnTo);
        $this->assertSame('https://signin.example/authorize?state='.$pending->state.'&challenge='.$pending->challenge(), $address);
        $this->assertSame([['authorizationAddress', [self::RETURN_ADDRESS]]], $server->calls);
    }

    public function test_a_page_to_go_back_to_is_always_a_path_on_the_frontend(): void
    {
        foreach (['https://elsewhere.example/', '//elsewhere.example/', '/\\elsewhere.example', 'portal', "/portal\r\nX: y", ''] as $returnTo) {
            $this->flow(new FakeAuthorizationServer)->start(self::RETURN_ADDRESS, $returnTo);

            $this->assertSame('/', $this->store->pending()?->returnTo, $returnTo);
        }
    }

    public function test_the_return_exchanges_the_code_with_the_secret_and_signs_the_person_in(): void
    {
        $pending = new PendingSignIn('theVerifier', 'theState', '/portal');
        $this->store->keepPending($pending);
        $grant = new TokenGrant('access', 'refresh', time() + 600);
        $server = new FakeAuthorizationServer([$grant]);

        $this->assertSame('/portal', $this->flow($server)->complete(self::RETURN_ADDRESS, ['code' => 'theCode', 'state' => 'theState']));
        $this->assertSame([['exchange', ['theCode', 'theVerifier', self::RETURN_ADDRESS]]], $server->calls);
        $this->assertSame(1, $this->store->signIns);
        $this->assertSame($grant, $this->store->grant());
        $this->assertNull($this->store->pending(), 'A sign-in is finished once.');
    }

    public function test_a_return_with_no_sign_in_started_is_refused(): void
    {
        $this->assertSame(SignInRefusal::NothingPending, $this->flow(new FakeAuthorizationServer)->complete(self::RETURN_ADDRESS, ['code' => 'c', 'state' => 's']));
    }

    public function test_a_return_with_another_state_is_refused_and_the_sign_in_is_used_up(): void
    {
        $this->store->keepPending(new PendingSignIn('theVerifier', 'theState', '/'));
        $server = new FakeAuthorizationServer;
        $flow = $this->flow($server);

        $this->assertSame(SignInRefusal::StateMismatch, $flow->complete(self::RETURN_ADDRESS, ['code' => 'c', 'state' => 'otherState']));
        $this->assertSame(SignInRefusal::NothingPending, $flow->complete(self::RETURN_ADDRESS, ['code' => 'c', 'state' => 'theState']));
        $this->assertSame([], $server->calls);
        $this->assertSame(0, $this->store->signIns);
    }

    public function test_a_return_with_an_error_or_no_code_is_not_signed_in(): void
    {
        foreach ([['error' => 'access_denied', 'state' => 'theState'], ['state' => 'theState'], ['code' => ['x'], 'state' => 'theState'], ['code' => 'c', 'error' => 'x', 'state' => 'theState']] as $query) {
            $this->store->keepPending(new PendingSignIn('theVerifier', 'theState', '/'));

            $this->assertSame(SignInRefusal::NotSignedIn, $this->flow(new FakeAuthorizationServer)->complete(self::RETURN_ADDRESS, $query));
        }
        $this->assertSame(0, $this->store->signIns);
        $this->assertTrue($this->log->has('info', 'A sign-in came back without a code'));
    }

    public function test_a_code_the_token_address_refuses_signs_nobody_in(): void
    {
        $this->store->keepPending(new PendingSignIn('theVerifier', 'theState', '/'));

        $answer = $this->flow(new FakeAuthorizationServer([SignInRefusal::Refused]))->complete(self::RETURN_ADDRESS, ['code' => 'c', 'state' => 'theState']);

        $this->assertSame(SignInRefusal::Refused, $answer);
        $this->assertNull($this->store->grant());
    }

    public function test_signing_out_ends_the_token_s_sign_in_session_then_forgets_the_session(): void
    {
        $this->store = new MemorySignInStore(new TokenGrant('access', 'refresh', time() + 600));
        $transport = new FakeApiTransport([[200, $this->currentToken('Session000000000000001')], [204, '']]);

        $this->assertTrue($this->flow(new FakeAuthorizationServer, $transport)->signOut());

        $this->assertSame([
            ['method' => 'GET', 'path' => '/api/v1/tokens/current'],
            ['method' => 'DELETE', 'path' => '/api/v1/people/Person0000000000000001/signInSessions/Session000000000000001'],
        ], $transport->calls);
        $this->assertSame(1, $this->store->signOuts);
    }

    public function test_a_session_that_cannot_be_ended_has_its_token_revoked_signs_out_here_and_says_the_session_lives_on(): void
    {
        $this->store = new MemorySignInStore(new TokenGrant('access', 'refresh', time() + 600));
        $transport = new FakeApiTransport([[200, $this->currentToken('Session000000000000001')], [404, $this->refusal('notFound')], [204, '']]);

        $this->assertFalse($this->flow(new FakeAuthorizationServer, $transport)->signOut());

        $this->assertSame([
            ['method' => 'GET', 'path' => '/api/v1/tokens/current'],
            ['method' => 'DELETE', 'path' => '/api/v1/people/Person0000000000000001/signInSessions/Session000000000000001'],
            ['method' => 'DELETE', 'path' => '/api/v1/tokens/current'],
        ], $transport->calls);
        $this->assertSame(1, $this->store->signOuts);
        $this->assertTrue($this->log->has('info', 'The sign-in session was not ended at sign-out'));
    }

    public function test_a_refused_revocation_still_signs_out_here_and_says_the_session_lives_on(): void
    {
        $this->store = new MemorySignInStore(new TokenGrant('access', 'refresh', time() + 600));
        $transport = new FakeApiTransport([[401, $this->refusal('noCredential')], [401, $this->refusal('noCredential')]]);

        $this->assertFalse($this->flow(new FakeAuthorizationServer, $transport)->signOut());

        $this->assertSame(1, $this->store->signOuts);
        $this->assertTrue($this->log->has('info', 'The token was not read at sign-out'));
        $this->assertTrue($this->log->has('info', 'The token was not revoked at sign-out'));
    }

    public function test_an_unreadable_answer_still_signs_out_here_and_says_the_session_lives_on(): void
    {
        $this->store = new MemorySignInStore(new TokenGrant('access', 'refresh', time() + 600));

        $this->assertFalse($this->flow(new FakeAuthorizationServer, new FakeApiTransport([[401, '{}']]))->signOut());

        $this->assertSame(1, $this->store->signOuts);
        $this->assertTrue($this->log->has('warning', 'The API answered the sign-out with something unexpected'));
    }

    public function test_signing_out_with_nobody_signed_in_calls_nothing(): void
    {
        $transport = new FakeApiTransport;

        $this->assertTrue($this->flow(new FakeAuthorizationServer, $transport)->signOut());

        $this->assertSame([], $transport->calls);
        $this->assertSame(1, $this->store->signOuts);
    }

    public function test_a_sign_out_while_the_api_is_unavailable_forgets_this_browser_and_says_the_session_lives_on(): void
    {
        $this->store = new MemorySignInStore(new TokenGrant('access', 'refresh', time() + 600));
        $transport = new FakeApiTransport([[503, $this->refusal('unavailable')], [503, $this->refusal('unavailable')]]);

        $this->assertFalse($this->flow(new FakeAuthorizationServer, $transport)->signOut());

        $this->assertSame(1, $this->store->signOuts);
        $this->assertNull($this->store->grant());
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->store = new MemorySignInStore;
        $this->log = new MemoryLogger;
    }

    /**
     * The flow over the fakes.
     *
     * @param  FakeAuthorizationServer  $server  The server's addresses.
     * @param  ?FakeApiTransport  $transport  The API; one that answers nothing when null.
     */
    private function flow(FakeAuthorizationServer $server, ?FakeApiTransport $transport = null): SignInFlow
    {
        return new SignInFlow($this->store, $server, new FixedRandomSource, new ApiClient($transport ?? new FakeApiTransport), $this->log);
    }

    /**
     * The API's answer to readCurrentToken for a token of a browser's session.
     *
     * @param  string  $signInSessionId  The session's id.
     */
    private function currentToken(string $signInSessionId): string
    {
        return (string) json_encode([
            'personId' => 'Person0000000000000001',
            'clientId' => 'Client0000000000000001',
            'personalTokenId' => null,
            'scope' => 'everything',
            'issuedAt' => gmdate('Y-m-d\\TH:i:s\\Z', time()),
            'expiresAt' => gmdate('Y-m-d\\TH:i:s\\Z', time() + 600),
            'signInSessionId' => $signInSessionId,
            'factors' => [],
            'rolePowersLive' => false,
            'rolePowersUntil' => null,
        ]);
    }

    /**
     * A refusal as the API answers it.
     *
     * @param  string  $code  Its code.
     */
    private function refusal(string $code): string
    {
        return (string) json_encode(['error' => ['code' => $code, 'message' => 'Refused.', 'devMessage' => 'Refused.', 'fields' => []]]);
    }
}
