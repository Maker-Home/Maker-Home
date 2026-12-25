<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SignIn;

use App\ApiClient\ApiClient;
use App\ApiClient\Omitted;
use App\Enums\SignInRefusal;
use App\Services\Api\BrowserHandle;
use App\Services\Api\RefusalsForPeople;
use App\Services\SignIn\SignInFlow;
use App\Support\Api\ShownRefusal;
use App\Support\FrontendWiring;
use App\Support\SignIn\PendingSignIn;
use App\Support\SignIn\TokenGrant;
use Illuminate\Http\Request;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeApiTransport;
use Tests\Support\FakeAuthorizationServer;
use Tests\Support\FixedRandomSource;
use Tests\Support\MemoryLogger;
use Tests\Support\MemorySignInStore;

/**
 * The sign-in flow from the form: a password signed in is finished with a code exchanged with its challenge's secret, a
 * second factor goes to the step, a refusal is the server's own words, the return address is the listed one the browser
 * used, and nothing typed reaches the log (API-13, SEC-19).
 */
final class SignInFlowTest extends TestCase
{
    /** The return address built from the first of the frontend's listed addresses. */
    private const string RETURN_URL = 'https://members.example.org/sign-in/return';

    private const string PASSWORDS = '/api/v1/frontendSignIns/passwords';

    private const string CODES = '/api/v1/frontendSignIns/codes';

    private const string SIGN_OUTS = '/api/v1/frontendSignIns/signOuts';

    private const string CURRENT_TOKEN = '/api/v1/tokens/current';

    private const string TOKENS_SESSION = '/api/v1/people/Person00/signInSessions/Sess0001';

    private const string HANDLE = 'aBrowserHandleOfFortyLettersAndDigits123';

    private const string NEW_HANDLE = 'aNewBrowserHandleOfFortyLettersAndDig456';

    private MemorySignInStore $store;

    private MemoryLogger $log;

    private BrowserHandle $handle;

    public function test_a_password_signed_in_is_finished_with_a_code_exchanged_with_the_secret_of_its_challenge(): void
    {
        $this->store->keepReturnTo('/portal/badge');
        $grant = new TokenGrant('access', 'refresh', time() + 600);
        $server = new FakeAuthorizationServer([$grant]);
        $transport = new FakeApiTransport([[200, '{"state":"signedIn"}', ['MH-Browser-Session' => self::NEW_HANDLE]], [200, '{"code":"theCode","secondFactorSetUpDue":false}']]);

        $next = $this->flow($server, $transport)->withPassword('someone@example.org', 'thePassword', Omitted::Field);

        $this->assertSame('/portal/badge', $next);
        $this->assertSame([['method' => 'POST', 'path' => self::PASSWORDS], ['method' => 'POST', 'path' => self::CODES]], $transport->calls);
        $this->assertSame(['address' => 'someone@example.org', 'password' => 'thePassword'], $transport->sent[0]['body']);
        $this->assertSame(self::HANDLE, $transport->headers[0]['MH-Browser-Session']);
        $this->assertSame(self::NEW_HANDLE, $transport->headers[1]['MH-Browser-Session'], 'The code is asked for under the handle the sign-in gave.');
        $asked = $transport->sent[1]['body'];
        $this->assertIsArray($asked);
        $this->assertSame(self::RETURN_URL, $asked['redirectUri']);
        $this->assertSame('exchange', $server->calls[0][0]);
        [$code, $verifier, $redirectUri] = $server->calls[0][1];
        $this->assertSame(['theCode', self::RETURN_URL], [$code, $redirectUri]);
        $this->assertSame((new PendingSignIn($verifier))->challenge(), $asked['codeChallenge'], 'The secret exchanged is the one the challenge was made from.');
        $this->assertSame(1, $this->store->signIns);
        $this->assertSame($grant, $this->store->grant());
        $this->assertNull($this->store->returnTo, 'The page to go back to is used once.');
    }

    public function test_a_password_that_needs_a_second_factor_goes_to_the_step_and_signs_nobody_in(): void
    {
        $transport = new FakeApiTransport([[200, '{"state":"secondFactorNeeded"}']]);

        $this->assertSame('/sign-in/second-factor?step=signIn', $this->flow(new FakeAuthorizationServer, $transport)->withPassword('a@example.org', 'p', Omitted::Field));

        $this->assertCount(1, $transport->calls, 'No code is asked for before the second factor.');
        $this->assertSame(0, $this->store->signIns);
    }

    public function test_a_refused_password_is_the_servers_own_words_and_signs_nobody_in(): void
    {
        $transport = new FakeApiTransport([[422, $this->refusal('signInRefused', 'That address and password do not go together.')]]);

        $next = $this->flow(new FakeAuthorizationServer, $transport)->withPassword('a@example.org', 'wrong', Omitted::Field);

        $this->assertInstanceOf(ShownRefusal::class, $next);
        $this->assertSame(['signInRefused', 'That address and password do not go together.'], [$next->code, $next->message]);
        $this->assertCount(1, $transport->calls);
        $this->assertSame(0, $this->store->signIns);
    }

    public function test_a_key_that_may_not_pass_sign_ins_on_is_its_own_refusal_and_is_logged_as_an_error_naming_the_key(): void
    {
        $transport = new FakeApiTransport([[403, $this->refusal('permissionMissing', 'You may not do that.', 'system.signIn.pass')]]);

        $this->assertSame(SignInRefusal::KeyMayNotSignIn, $this->flow(new FakeAuthorizationServer, $transport)->withPassword('a@example.org', 'p', Omitted::Field));

        $this->assertTrue($this->log->has('error', 'The frontend\'s key may not pass sign-ins on, so nobody can sign in here until it is replaced by a key that holds system.signIn.pass'));
        $this->assertSame('frontendKeyId', $this->log->entries()[0]['context']['keyId'] ?? null);
    }

    public function test_a_password_whose_answer_was_lost_says_to_sign_in_again_and_looks_for_nothing(): void
    {
        $server = new FakeAuthorizationServer([new TokenGrant('access', 'refresh', time() + 600)]);
        $transport = new FakeApiTransport([[504, $this->refusal('unexpected', 'It may have gone through.')], [200, '{"code":"theCode","secondFactorSetUpDue":false}']]);

        $this->assertSame(SignInRefusal::AnswerLost, $this->flow($server, $transport)->withPassword('a@example.org', 'p', Omitted::Field));

        $this->assertCount(1, $transport->calls, 'A sign-in the lost answer made gave a handle this browser never got, so no code is asked for under the old one.');
        $this->assertSame([], $server->calls);
        $this->assertSame(0, $this->store->signIns);
        $this->assertTrue($this->log->has('warning', 'The answer to a password was lost, so the person is told to sign in again'));
    }

    public function test_a_password_answered_outside_the_contract_with_no_new_handle_says_to_sign_in_again(): void
    {
        $transport = new FakeApiTransport([[200, '{"notAState":true}']]);

        $this->assertSame(SignInRefusal::AnswerLost, $this->flow(new FakeAuthorizationServer, $transport)->withPassword('a@example.org', 'p', Omitted::Field));

        $this->assertCount(1, $transport->calls);
    }

    public function test_a_password_answered_unreadably_with_a_new_handle_is_finished_once_under_that_handle(): void
    {
        $grant = new TokenGrant('access', 'refresh', time() + 600);
        $transport = new FakeApiTransport([[200, '{"notAState":true}', ['MH-Browser-Session' => self::NEW_HANDLE]], [200, '{"code":"theCode","secondFactorSetUpDue":false}']]);

        $this->assertSame('/portal', $this->flow(new FakeAuthorizationServer([$grant]), $transport)->withPassword('a@example.org', 'p', Omitted::Field), 'With no page kept, the member\'s home.');

        $this->assertSame(self::NEW_HANDLE, $transport->headers[1]['MH-Browser-Session'], 'The code is asked for under the handle the answer gave.');
        $this->assertSame($grant, $this->store->grant());
    }

    public function test_a_password_answered_unreadably_with_a_new_handle_that_signed_nobody_in_says_to_sign_in_again(): void
    {
        $transport = new FakeApiTransport([[200, '{"notAState":true}', ['MH-Browser-Session' => self::NEW_HANDLE]], [401, $this->refusal('signInNeeded', 'Sign in.')]]);

        $this->assertSame(SignInRefusal::AnswerLost, $this->flow(new FakeAuthorizationServer, $transport)->withPassword('a@example.org', 'p', Omitted::Field));

        $this->assertCount(2, $transport->calls, 'Finished once, and no more.');
    }

    public function test_a_state_this_frontend_does_not_know_is_unavailable(): void
    {
        $transport = new FakeApiTransport([[200, '{"state":"somethingNew"}']]);

        $this->assertSame(SignInRefusal::Unavailable, $this->flow(new FakeAuthorizationServer, $transport)->withPassword('a@example.org', 'p', Omitted::Field));
        $this->assertTrue($this->log->has('warning', 'The server answered a sign-in state this frontend does not know'));
    }

    public function test_nothing_typed_reaches_the_log(): void
    {
        $transport = new FakeApiTransport([[422, $this->refusal('signInRefused', 'No.')]]);

        $this->flow(new FakeAuthorizationServer, $transport)->withPassword('a@example.org', 'theTypedPassword', Omitted::Field);

        $this->assertStringNotContainsString('theTypedPassword', (string) json_encode($this->log->entries()));
    }

    public function test_a_finish_that_is_due_a_second_factors_set_up_keeps_the_page_for_after_it_and_goes_to_the_set_up(): void
    {
        $this->store->keepReturnTo('/admin/people');
        $transport = new FakeApiTransport([[200, '{"code":"theCode","secondFactorSetUpDue":true}']]);

        $next = $this->flow(new FakeAuthorizationServer([new TokenGrant('access', 'refresh', time() + 600)]), $transport)->finish();

        $this->assertSame('/portal/security/sign-in', $next);
        $this->assertSame('/admin/people', $this->store->afterSetUp);
        $this->assertSame(1, $this->store->signIns);
    }

    public function test_the_return_address_is_the_listed_address_the_browser_used_and_never_a_host_that_is_not_listed(): void
    {
        $listed = $this->flow(new FakeAuthorizationServer, null, 'https://frontend.example:8443/sign-in/password')->returnUrl();
        $forged = $this->flow(new FakeAuthorizationServer, null, 'https://forged.example/sign-in/password')->returnUrl();

        $this->assertSame('https://frontend.example:8443/sign-in/return', $listed);
        $this->assertSame(self::RETURN_URL, $forged);
    }

    public function test_a_finish_asks_the_code_and_exchanges_it_for_the_listed_return_address_whatever_the_host(): void
    {
        $server = new FakeAuthorizationServer([new TokenGrant('access', 'refresh', time() + 600)]);
        $transport = new FakeApiTransport([[200, '{"code":"theCode","secondFactorSetUpDue":false}']]);

        $this->flow($server, $transport, 'https://forged.example/sign-in/finish')->finish();

        $asked = $transport->sent[0]['body'];
        $this->assertIsArray($asked);
        $this->assertSame(self::RETURN_URL, $asked['redirectUri'] ?? null);
        $this->assertSame(self::RETURN_URL, $server->calls[0][1][2]);
    }

    public function test_a_finish_for_a_browser_that_holds_no_handle_asks_the_server_nothing(): void
    {
        $this->handle->forget();
        $transport = new FakeApiTransport;

        $this->assertSame(SignInRefusal::NotSignedIn, $this->flow(new FakeAuthorizationServer, $transport)->finish());

        $this->assertSame([], $transport->calls);
    }

    public function test_a_handle_answered_as_not_signed_in_is_not_finished_silently_again_and_another_handle_is(): void
    {
        $flow = $this->flow(new FakeAuthorizationServer, new FakeApiTransport([[401, $this->refusal('signInNeeded', 'Sign in.')]]));
        $this->assertTrue($flow->mayFinishSilently());

        $this->assertSame(SignInRefusal::NotSignedIn, $flow->finish());

        $this->assertFalse($flow->mayFinishSilently());
        $this->assertSame(hash('sha256', self::HANDLE), $this->store->handleNotSignedIn, 'The digest is kept, never the handle.');
        $this->handle->replace(self::NEW_HANDLE);
        $this->assertTrue($flow->mayFinishSilently());
    }

    public function test_a_finish_for_a_browser_not_signed_in_at_the_server_signs_nobody_in_and_keeps_the_page(): void
    {
        $this->store->keepReturnTo('/portal');
        $server = new FakeAuthorizationServer;

        $this->assertSame(SignInRefusal::NotSignedIn, $this->flow($server, new FakeApiTransport([[401, $this->refusal('signInNeeded', 'Sign in.')]]))->finish());

        $this->assertSame([], $server->calls);
        $this->assertSame('/portal', $this->store->returnTo);
    }

    public function test_a_code_the_token_address_refuses_signs_nobody_in(): void
    {
        $answer = $this->flow(new FakeAuthorizationServer([SignInRefusal::Refused]), new FakeApiTransport([[200, '{"code":"theCode","secondFactorSetUpDue":false}']]))->finish();

        $this->assertSame(SignInRefusal::Refused, $answer);
        $this->assertNull($this->store->grant());
    }

    public function test_a_code_that_is_not_given_is_over_the_limit_or_unavailable(): void
    {
        $over = $this->flow(new FakeAuthorizationServer, new FakeApiTransport([[429, $this->refusal('overLimit', 'Wait.')]]))->finish();
        $refused = $this->flow(new FakeAuthorizationServer, new FakeApiTransport([[422, $this->refusal('redirectUriRefused', 'Not registered.')]]))->finish();
        $unreadable = $this->flow(new FakeAuthorizationServer, new FakeApiTransport([[200, '{}']]))->finish();

        $this->assertSame([SignInRefusal::OverLimit, SignInRefusal::Unavailable, SignInRefusal::Unavailable], [$over, $refused, $unreadable]);
        $this->assertSame(0, $this->store->signIns);
    }

    public function test_a_page_to_go_back_to_is_always_a_path_on_the_frontend(): void
    {
        foreach (['https://elsewhere.example/', '//elsewhere.example/', '/\\elsewhere.example', 'portal', "/portal\r\nX: y", ''] as $returnTo) {
            $this->flow(new FakeAuthorizationServer)->keepReturnTo($returnTo);

            $this->assertSame('/', $this->store->returnTo, $returnTo);
        }
    }

    public function test_signing_out_tells_the_server_keeps_the_new_handle_and_forgets_the_session(): void
    {
        $this->store = new MemorySignInStore(new TokenGrant('access', 'refresh', time() + 600));
        $transport = new FakeApiTransport([[200, $this->currentToken()], [204, ''], [204, '', ['MH-Browser-Session' => self::NEW_HANDLE]]]);

        $this->assertTrue($this->flow(new FakeAuthorizationServer, $transport)->signOut());

        $this->assertSame([['method' => 'GET', 'path' => self::CURRENT_TOKEN], ['method' => 'DELETE', 'path' => self::TOKENS_SESSION], ['method' => 'POST', 'path' => self::SIGN_OUTS]], $transport->calls);
        $this->assertSame(self::HANDLE, $transport->headers[2]['MH-Browser-Session']);
        $this->assertSame(self::NEW_HANDLE, $this->handle->current());
        $this->assertSame(1, $this->store->signOuts);
        $this->assertNull($this->store->grant());
    }

    public function test_signing_out_ends_the_tokens_own_sign_in_session_where_the_handle_names_a_browser_signed_in_to_none(): void
    {
        $this->store = new MemorySignInStore(new TokenGrant('access', 'refresh', time() + 600));
        $transport = new FakeApiTransport([[200, $this->currentToken()], [204, ''], [204, '', ['MH-Browser-Session' => self::NEW_HANDLE]]]);

        $this->assertTrue($this->flow(new FakeAuthorizationServer, $transport)->signOut());

        $this->assertSame(['method' => 'DELETE', 'path' => self::TOKENS_SESSION], $transport->calls[1], 'The session the token names is ended, whatever the handle names.');
        $this->assertNull($this->store->grant());
    }

    public function test_a_tokens_session_that_cannot_be_ended_is_told_and_the_sign_out_goes_on(): void
    {
        $this->store = new MemorySignInStore(new TokenGrant('access', 'refresh', time() + 600));
        $transport = new FakeApiTransport([[401, $this->refusal('notSignedIn', 'Sign in again.')], [204, '']]);

        $this->assertTrue($this->flow(new FakeAuthorizationServer, $transport)->signOut());

        $this->assertSame(['method' => 'POST', 'path' => self::SIGN_OUTS], $transport->calls[1]);
        $this->assertTrue($this->log->has('warning', 'The sign-in session of the token held here was not ended at the sign-out'));
        $this->assertSame(1, $this->store->signOuts);
    }

    public function test_signing_out_with_nobody_signed_in_here_still_tells_the_server(): void
    {
        $transport = new FakeApiTransport([[204, '']]);

        $this->assertTrue($this->flow(new FakeAuthorizationServer, $transport)->signOut());

        $this->assertCount(1, $transport->calls);
        $this->assertSame(1, $this->store->signOuts);
    }

    public function test_a_sign_out_the_server_could_not_be_told_of_forgets_the_handle_and_the_session(): void
    {
        $this->store = new MemorySignInStore(new TokenGrant('access', 'refresh', time() + 600));

        $this->assertFalse($this->flow(new FakeAuthorizationServer, new FakeApiTransport([[503, $this->refusal('unavailable', 'Not now.')], [503, $this->refusal('unavailable', 'Not now.')]]))->signOut());

        $this->assertNull($this->handle->current(), 'No silent finish follows from a handle whose sign-in may live on.');
        $this->assertTrue($this->handle->toForget());
        $this->assertSame(1, $this->store->signOuts);
        $this->assertTrue($this->log->has('warning', 'The server was not told of a sign-out'));
    }

    public function test_a_sign_out_answered_with_something_unexpected_forgets_the_handle_too(): void
    {
        $this->assertFalse($this->flow(new FakeAuthorizationServer, new FakeApiTransport([[401, '{}']]))->signOut());

        $this->assertNull($this->handle->current());
        $this->assertTrue($this->log->has('warning', 'The API answered the sign-out with something unexpected'));
    }

    public function test_a_browser_with_no_handle_is_never_finished_silently(): void
    {
        $flow = $this->flow(new FakeAuthorizationServer);
        $this->assertTrue($flow->mayFinishSilently());

        $this->handle->forget();

        $this->assertFalse($flow->mayFinishSilently());
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->store = new MemorySignInStore;
        $this->log = new MemoryLogger;
        $this->handle = new BrowserHandle;
        $this->handle->arrived(self::HANDLE);
    }

    /**
     * The flow over the fakes.
     *
     * @param  FakeAuthorizationServer  $server  The token address.
     * @param  ?FakeApiTransport  $transport  The API; one that answers nothing when null.
     * @param  string  $url  The address the request to the frontend was made at.
     */
    private function flow(FakeAuthorizationServer $server, ?FakeApiTransport $transport = null, string $url = 'https://members.example.org/sign-in/password'): SignInFlow
    {
        $transport = ($transport ?? new FakeApiTransport)->keepingHandlesIn($this->handle);
        $wiring = new FrontendWiring('https://api.example', 'mhk_frontendKeyId_theSecret', 'frontendClient', 'clientSecret', 'https://source.example', '', '', 'https://members.example.org, https://frontend.example:8443');

        return new SignInFlow($this->store, $server, new FixedRandomSource, new ApiClient($transport), $this->handle, new RefusalsForPeople($this->log), $wiring, $this->log, Request::create($url, 'POST'));
    }

    /**
     * The token in use, as the API answers it: of a person's sign-in session.
     */
    private function currentToken(): string
    {
        return (string) json_encode(['etag' => '"rfbeb3c519c4a04802fd5f1e226958ca0"', 'person' => ['id' => 'Person00', 'etag' => '"r7fedada19a6d6a35f928409507684bc0"', 'name' => 'Sample Person'], 'signInAddress' => null, 'grantedPermissions' => [], 'clientId' => 'Client00', 'personalTokenId' => null, 'scopes' => ['everything'], 'issuedAt' => gmdate('Y-m-d\TH:i:s\Z', time() - 60), 'expiresAt' => gmdate('Y-m-d\TH:i:s\Z', time() + 600), 'signInSessionId' => 'Sess0001', 'factors' => [], 'rolePowersLive' => true, 'rolePowersUntil' => null, 'teaching' => false, 'schedulesSessions' => false, 'onFamilyAccount' => false, 'member' => false, 'photoUrl' => null]);
    }

    /**
     * A refusal as the API answers it.
     *
     * @param  string  $code  Its code.
     * @param  string  $message  Its words for the person.
     * @param  ?string  $permission  The permission missing, for `permissionMissing`.
     */
    private function refusal(string $code, string $message, ?string $permission = null): string
    {
        $error = ['code' => $code, 'message' => $message, 'devMessage' => 'Refused.', 'fields' => new \stdClass];
        if ($permission !== null) {
            $error['permission'] = $permission;
        }

        return (string) json_encode(['error' => $error]);
    }
}
