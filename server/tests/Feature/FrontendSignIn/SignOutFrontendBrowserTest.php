<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

/**
 * Signing a browser out through a first-party frontend (docs/design.md SEC-21, API-15): the sign-in
 * session ends and the token issued under it with it, the browser's session starts afresh under a new
 * handle and gives no code, the person's other sign-ins go on, and a browser that was not signed in is
 * answered the same; a field the operation does not declare is refused.
 */
final class SignOutFrontendBrowserTest extends FrontendSignInTestCase
{
    public function test_signing_out_ends_the_sign_in_and_its_token_and_gives_a_new_handle(): void
    {
        $signedIn = $this->signedIn();
        $asked = $this->askCode($signedIn['handle']);
        $token = (string) $this->exchange((string) $asked['response']->json('code'), $asked['verifier'])->json('access_token');
        $elsewhere = $this->signedIn($signedIn['person']);

        $response = $this->signOut($signedIn['handle']);

        $response->assertStatus(204);
        $this->assertSame('', (string) $response->getContent());
        $handle = $this->handleOf($response);
        $this->assertNotSame($signedIn['handle'], $handle);
        $this->assertNotNull($this->stored($signedIn['session'])->ended_at);
        $this->callOperation('GET', '/api/v1/tokens/current', headers: ['Authorization' => 'Bearer '.$token])->assertStatus(401);
        $this->askCode($handle)['response']->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
        $this->askCode($signedIn['handle'])['response']->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
        $this->assertNull($this->stored($elsewhere['session'])->ended_at, 'The person\'s other sign-in goes on.');
    }

    public function test_a_browser_that_was_not_signed_in_is_answered_the_same(): void
    {
        $this->signOut($this->newHandle())->assertStatus(204);
        $this->signOut(null)->assertStatus(204);
    }

    public function test_a_field_the_operation_does_not_declare_is_refused_and_signs_nobody_out(): void
    {
        $signedIn = $this->signedIn();

        $refused = $this->callOperation('POST', self::SIGN_OUTS, ['everywhere' => true], $this->through($signedIn['handle']));

        $refused->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertNull($this->stored($signedIn['session'])->ended_at);
    }
}
