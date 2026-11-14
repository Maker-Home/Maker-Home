<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Enums\SignIn\SignInFactor;
use App\Enums\SignInPages\LinkKind;
use App\Services\SignInPages\SignInLinks;
use App\Support\SignInPages\SignInPagesNotices;

/**
 * The operation pressSignInLink (docs/design.md SEC-20, SEC-32, R96): the press signs in the browser that
 * opened the link and presses it, with the emailed link proven, answers `signedIn` with a new handle and
 * uses the link up; a browser with no sign-in link open, or with a reset link open, is answered
 * `linkNotWorking`; and the operation takes no input.
 */
final class PressSignInLinkTest extends FrontendSignInLinksTestCase
{
    public function test_a_press_signs_the_browser_in_with_a_new_handle_and_uses_the_link_up(): void
    {
        $person = $this->people->withSignIn();
        $secret = $this->linkFor($this->addressOf($person), 'signIn', SignInPagesNotices::SIGN_IN_LINK);
        $handle = $this->opened($secret);

        $response = $this->press($handle);

        $response->assertStatus(200);
        $this->assertSame(['state' => 'signedIn'], $response->json());
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertNotSame($handle, $this->handleOf($response), 'A sign-in gives a new handle.');
        $this->assertFalse($this->hasRow($handle), 'The old handle names nothing now.');
        $sessions = $this->openSessionsOf($person);
        $this->assertCount(1, $sessions);
        $this->assertNotNull($sessions[0]->provenAt(SignInFactor::EmailedLink));
        $this->assertNotNull($this->linkOf($secret)->used_at);
    }

    public function test_a_browser_with_no_sign_in_link_open_is_answered_link_not_working(): void
    {
        $person = $this->people->withSignIn();
        $reset = $this->app->make(SignInLinks::class)->issue($person, LinkKind::Reset);
        $withReset = $this->opened(self::secretOf($reset->address));

        foreach ([$this->press($withReset), $this->pass('linkPresses'), $this->press($this->frontends->handle($this->frontend))] as $answer) {
            $answer->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');
        }
        $this->assertNull($this->linkOf(self::secretOf($reset->address))->used_at);
        $this->assertSame([], $this->openSessionsOf($person));
    }

    public function test_an_undeclared_input_field_is_refused_and_nothing_is_pressed(): void
    {
        $person = $this->people->withSignIn();
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkKind::SignIn);
        $handle = $this->opened(self::secretOf($issued->address));

        $this->pass('linkPresses', ['secret' => self::secretOf($issued->address)], $handle)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['secret']]]);

        $this->assertNull($this->linkOf(self::secretOf($issued->address))->used_at);
        $this->assertSame([], $this->openSessionsOf($person));
    }
}
