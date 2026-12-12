<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

/**
 * The second factor before anything is issued (docs/design.md SEC-2, API-13): after a right password a
 * person with a second factor holds only a sign-in in progress in the browser's session, so no code is
 * given for the browser, no sign-in session is started and no code is written, however often it asks.
 */
final class SecondFactorFirstTest extends FrontendSignInTestCase
{
    public function test_after_the_password_alone_no_code_is_given_and_nothing_is_signed_in(): void
    {
        $made = $this->withAuthenticator();
        $response = $this->signIn($this->addressOf($made['person']));
        $response->assertStatus(200)->assertJsonPath('state', 'secondFactorNeeded');
        $handle = $this->handleOf($response);

        foreach (range(1, 2) as $ask) {
            $asked = $this->askCode($handle)['response'];

            $asked->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
            $this->assertSame($handle, $this->handleOf($asked), 'The sign-in in progress is kept in the browser\'s session.');
        }
        $this->assertSame([], $this->openSessionsOf($made['person']));
    }
}
