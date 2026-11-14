<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignIn;

use App\Support\SignInPages\SignInPagesSettings;

/**
 * A browser that signed in before, through a first-party frontend (docs/design.md SEC-20, SEC-63): its
 * marks live in the session its handle names, so it is not held by wrong guesses made at its address from
 * elsewhere, and it keeps them when it signs out, under a handle its frontend's key still knows; a browser
 * with another handle is a stranger to the address.
 */
final class KnownBrowserTest extends FrontendSignInTestCase
{
    public function test_a_browser_that_signed_in_before_is_not_held_by_guesses_made_elsewhere_even_after_signing_out(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 1);
        $this->freezeTime();
        $own = $this->handleOf($this->signOut($this->signedIn($person)['handle']));
        foreach (range(1, 3) as $guess) {
            $this->signIn($this->addressOf($person), 'a wrong password tried');
        }

        $stranger = $this->signIn($this->addressOf($person), handle: $this->newHandle());
        $owner = $this->signIn($this->addressOf($person), handle: $own);

        $stranger->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $owner->assertStatus(200)->assertJsonPath('state', 'signedIn');
    }

    public function test_the_handle_a_sign_out_gives_is_still_the_frontends(): void
    {
        $signedIn = $this->signedIn();

        $after = $this->handleOf($this->signOut($signedIn['handle']));
        $kept = $this->askCode($after)['response'];

        $this->assertSame($after, $this->handleOf($kept), 'The new handle is known to the key that opened it, and is not replaced.');
    }
}
