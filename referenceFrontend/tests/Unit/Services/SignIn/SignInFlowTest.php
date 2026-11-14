<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SignIn;

use App\ApiClient\ApiClient;
use App\Enums\SignInRefusal;
use App\Services\Api\BrowserHandle;
use App\Services\Api\RefusalsForPeople;
use App\Services\SignIn\SignInFlow;
use App\Support\Api\ShownRefusal;
use App\Support\FrontendWiring;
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

    private const string PASSWORDS = '/api/v1/frontendSignIns/passwords';

    private const string CODES = '/api/v1/frontendSignIns/codes';

    private const string SIGN_OUTS = '/api/v1/frontendSignIns/signOuts';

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

        $next = $this->flow($server, $transport)->withPassword('someone@example.org', 'thePassword', self::RETURN_ADDRESS);

        $this->assertSame('/portal/badge', $next);
        $this->assertSame([['method' => 'POST', 'path' => self::PASSWORDS], ['method' => 'POST', 'path' => self::CODES]], $transport->calls);
        $this->assertSame(['address' => 'someone@example.org', 'password' => 'thePassword'], $transport->sent[0]['body']);
        $this->assertSame(self::HANDLE, $transport->headers[0]['MH-Browser-Session']);
        $this->assertSame(self::NEW_HANDLE, $transport->headers[1]['MH-Browser-Session'], 'The code is asked for under the handle the sign-in gave.');
        $asked = $transport->sent[1]['body'];
        $this->assertIsArray($asked);
        $this->assertSame(self::RETURN_ADDRESS, $asked['redirectUri']);
        $this->assertSame('exchange', $server->calls[0][0]);
        [$code, $verifier, $redirectUri] = $server->calls[0][1];
        $this->assertSame(['theCode', self::RETURN_ADDRESS], [$code, $redirectUri]);
        $this->assertSame((new PendingSignIn($verifier))->challenge(), $asked['codeChallenge'], 'The secret exchanged is the one the challenge was made from.');
        $this->assertSame(1, $this->store->signIns);
        $this->assertSame($grant, $this->store->grant());
        $this->assertNull($this->store->returnTo, 'The page to go back to is used once.');
    }

    public function test_a_password_that_needs_a_second_factor_goes_to_the_step_and_signs_nobody_in(): void
    {
        $transport = new FakeApiTransport([[200, '{"state":"secondFactorNeeded"}']]);

        $this->assertSame('/signIn/secondFactor?step=signIn', $this->flow(new FakeAuthorizationServer, $transport)->withPassword('a@example.org', 'p', self::RETURN_ADDRESS));

        $this->assertCount(1, $transport->calls, 'No code is asked for before the second factor.');
        $this->assertSame(0, $this->store->signIns);
    }

    public function test_a_refused_password_is_the_servers_own_words_and_signs_nobody_in(): void
    {
        $transport = new FakeApiTransport([[422, $this->refusal('signInRefused', 'That address and password do not go together.')]]);

        $next = $this->flow(new FakeAuthorizationServer, $transport)->withPassword('a@example.org', 'wrong', self::RETURN_ADDRESS);

        $this->assertInstanceOf(ShownRefusal::class, $next);
        $this->assertSame(['signInRefused', 'That address and password do not go together.'], [$next->code, $next->message]);
        $this->assertCount(1, $transport->calls);
        $this->assertSame(0, $this->store->signIns);
    }

    public function test_a_key_that_may_not_pass_sign_ins_on_is_its_own_refusal_and_is_logged_as_an_error_naming_the_key(): void
    {
        $transport = new FakeApiTransport([[403, $this->refusal('permissionMissing', 'You may not do that.', 'system.signIn.pass')]]);

        $this->assertSame(SignInRefusal::KeyMayNotSignIn, $this->flow(new FakeAuthorizationServer, $transport)->withPassword('a@example.org', 'p', self::RETURN_ADDRESS));

        $this->assertTrue($this->log->has('error', 'The frontend\'s key may not pass sign-ins on, so nobody can sign in here until it is replaced by a key that holds system.signIn.pass'));
        $this->assertSame('frontendKeyId', $this->log->entries()[0]['context']['keyId'] ?? null);
    }

    public function test_a_password_whose_answer_was_lost_looks_once_for_the_sign_in_it_may_have_made(): void
    {
        $grant = new TokenGrant('access', 'refresh', time() + 600);
        $transport = new FakeApiTransport([[504, $this->refusal('unexpected', 'It may have gone through.')], [200, '{"code":"theCode","secondFactorSetUpDue":false}']]);

        $this->assertSame('/portal', $this->flow(new FakeAuthorizationServer([$grant]), $transport)->withPassword('a@example.org', 'p', self::RETURN_ADDRESS), 'With no page kept, the member\'s home.');

        $this->assertSame($grant, $this->store->grant());
    }

    public function test_a_password_whose_answer_was_lost_and_made_no_sign_in_is_unavailable(): void
    {
        $transport = new FakeApiTransport([[504, $this->refusal('unexpected', 'It may have gone through.')], [401, $this->refusal('signInNeeded', 'Sign in.')]]);

        $this->assertSame(SignInRefusal::Unavailable, $this->flow(new FakeAuthorizationServer, $transport)->withPassword('a@example.org', 'p', self::RETURN_ADDRESS));

        $this->assertCount(2, $transport->calls, 'Looked for once, and no more.');
        $this->assertSame(0, $this->store->signIns);
    }

    public function test_a_state_this_frontend_does_not_know_is_unavailable(): void
    {
        $transport = new FakeApiTransport([[200, '{"state":"somethingNew"}']]);

        $this->assertSame(SignInRefusal::Unavailable, $this->flow(new FakeAuthorizationServer, $transport)->withPassword('a@example.org', 'p', self::RETURN_ADDRESS));
        $this->assertTrue($this->log->has('warning', 'The server answered a sign-in state this frontend does not know'));
    }

    public function test_nothing_typed_reaches_the_log(): void
    {
        $transport = new FakeApiTransport([[422, $this->refusal('signInRefused', 'No.')]]);

        $this->flow(new FakeAuthorizationServer, $transport)->withPassword('a@example.org', 'theTypedPassword', self::RETURN_ADDRESS);

        $this->assertStringNotContainsString('theTypedPassword', (string) json_encode($this->log->entries()));
    }

    public function test_a_finish_that_is_due_a_second_factors_set_up_keeps_the_page_for_after_it_and_goes_to_the_set_up(): void
    {
        $this->store->keepReturnTo('/admin/people');
        $transport = new FakeApiTransport([[200, '{"code":"theCode","secondFactorSetUpDue":true}']]);

        $next = $this->flow(new FakeAuthorizationServer([new TokenGrant('access', 'refresh', time() + 600)]), $transport)->finish(self::RETURN_ADDRESS);

        $this->assertSame('/portal/security/secondFactors', $next);
        $this->assertSame('/admin/people', $this->store->afterSetUp);
        $this->assertSame(1, $this->store->signIns);
    }

    public function test_a_finish_for_a_browser_not_signed_in_at_the_server_signs_nobody_in_and_keeps_the_page(): void
    {
        $this->store->keepReturnTo('/portal');
        $server = new FakeAuthorizationServer;

        $this->assertSame(SignInRefusal::NotSignedIn, $this->flow($server, new FakeApiTransport([[401, $this->refusal('signInNeeded', 'Sign in.')]]))->finish(self::RETURN_ADDRESS));

        $this->assertSame([], $server->calls);
        $this->assertSame('/portal', $this->store->returnTo);
    }

    public function test_a_code_the_token_address_refuses_signs_nobody_in(): void
    {
        $answer = $this->flow(new FakeAuthorizationServer([SignInRefusal::Refused]), new FakeApiTransport([[200, '{"code":"theCode","secondFactorSetUpDue":false}']]))->finish(self::RETURN_ADDRESS);

        $this->assertSame(SignInRefusal::Refused, $answer);
        $this->assertNull($this->store->grant());
    }

    public function test_a_code_that_is_not_given_is_over_the_limit_or_unavailable(): void
    {
        $over = $this->flow(new FakeAuthorizationServer, new FakeApiTransport([[429, $this->refusal('overLimit', 'Wait.')]]))->finish(self::RETURN_ADDRESS);
        $refused = $this->flow(new FakeAuthorizationServer, new FakeApiTransport([[422, $this->refusal('returnAddressRefused', 'Not registered.')]]))->finish(self::RETURN_ADDRESS);
        $unreadable = $this->flow(new FakeAuthorizationServer, new FakeApiTransport([[200, '{}']]))->finish(self::RETURN_ADDRESS);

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
        $transport = new FakeApiTransport([[204, '', ['MH-Browser-Session' => self::NEW_HANDLE]]]);

        $this->assertTrue($this->flow(new FakeAuthorizationServer, $transport)->signOut());

        $this->assertSame([['method' => 'POST', 'path' => self::SIGN_OUTS]], $transport->calls);
        $this->assertSame(self::HANDLE, $transport->headers[0]['MH-Browser-Session']);
        $this->assertSame(self::NEW_HANDLE, $this->handle->current());
        $this->assertSame(1, $this->store->signOuts);
        $this->assertNull($this->store->grant());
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

        $this->assertFalse($this->flow(new FakeAuthorizationServer, new FakeApiTransport([[503, $this->refusal('unavailable', 'Not now.')]]))->signOut());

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

    public function test_the_flow_knows_whether_the_browser_holds_a_handle(): void
    {
        $flow = $this->flow(new FakeAuthorizationServer);
        $this->assertTrue($flow->browserHasHandle());

        $this->handle->forget();

        $this->assertFalse($flow->browserHasHandle());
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
     */
    private function flow(FakeAuthorizationServer $server, ?FakeApiTransport $transport = null): SignInFlow
    {
        $transport = ($transport ?? new FakeApiTransport)->keepingHandlesIn($this->handle);
        $wiring = new FrontendWiring('https://api.example', 'https://signin.example', 'mhk_frontendKeyId_theSecret', 'frontendClient', 'clientSecret', 'https://source.example', '');

        return new SignInFlow($this->store, $server, new FixedRandomSource, new ApiClient($transport), $this->handle, new RefusalsForPeople($this->log), $wiring, $this->log);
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
