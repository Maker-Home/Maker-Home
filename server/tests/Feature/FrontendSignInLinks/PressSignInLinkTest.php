<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Enums\SignIn\SignInFactor;
use App\Enums\SignInPages\LinkType;
use App\Services\RateLimits\TrustedCallerAddress;
use App\Services\SignInPages\SignInLinks;
use App\Support\SignInPages\SignInPagesNotices;
use Tests\ApiTestCase;

/**
 * The operation pressSignInLink (docs/design.md SEC-20, SEC-32, R96): the press signs in the browser that
 * opened the link and presses it, with the emailed link proven, answers `signedIn` with a new handle and
 * uses the link up; a press names the opening its page showed, and one that names an opening replaced by
 * another link opened in the browser since is refused `anotherLinkOpened`, changing nothing; a browser
 * with no sign-in link open, or with a reset link open, is answered `linkNotWorking`; and the operation
 * takes no input but the opening.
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
        $this->assertSame(['state' => 'signedIn'], ApiTestCase::withoutTags($response->json()));
        $this->assertSame('no-store', $response->headers->get('Cache-Control'));
        $this->assertNotSame($handle, $this->handleOf($response), 'A sign-in gives a new handle.');
        $this->assertFalse($this->hasRow($handle), 'The old handle names nothing now.');
        $sessions = $this->openSessionsOf($person);
        $this->assertCount(1, $sessions);
        $this->assertNotNull($sessions[0]->provenAt(SignInFactor::EmailedLink));
        $this->assertNotNull($this->linkOf($secret)->used_at);
    }

    public function test_a_press_of_the_page_that_named_one_link_never_signs_in_as_the_link_opened_after_it(): void
    {
        $shown = $this->people->withSignIn();
        $other = $this->people->withSignIn();
        $shownLink = $this->linkFor($this->addressOf($shown), 'signIn', SignInPagesNotices::SIGN_IN_LINK);
        $otherLink = $this->linkFor($this->addressOf($other), 'signIn', SignInPagesNotices::SIGN_IN_LINK);
        $opened = $this->pass('openedLinks', ['secret' => $shownLink]);
        $opened->assertStatus(200)->assertJsonPath('name', $shown->display_name);
        $shownOpening = (string) $opened->json('openingId');
        $handle = $this->handleOf($opened);
        $later = $this->pass('openedLinks', ['secret' => $otherLink], $handle);
        $later->assertStatus(200)->assertJsonPath('name', $other->display_name);
        $handle = $this->handleOf($later);

        $refused = $this->pass('linkPresses', ['openingId' => $shownOpening], $handle);

        $refused->assertStatus(409)->assertJsonPath('error.code', 'anotherLinkOpened');
        $this->assertSame([], $this->openSessionsOf($shown));
        $this->assertSame([], $this->openSessionsOf($other), 'The link opened after the page was shown signs nobody in.');
        $this->assertNull($this->linkOf($shownLink)->used_at);
        $this->assertNull($this->linkOf($otherLink)->used_at);

        $this->pass('linkPresses', ['openingId' => (string) $later->json('openingId')], $this->handleOf($refused))
            ->assertStatus(200)->assertJsonPath('state', 'signedIn');
        $this->assertCount(1, $this->openSessionsOf($other), 'The page drawn again for the link open now presses it.');
        $this->assertNull($this->linkOf($shownLink)->used_at);
    }

    public function test_a_browser_with_no_sign_in_link_open_is_answered_link_not_working(): void
    {
        $person = $this->people->withSignIn();
        $reset = $this->app->make(SignInLinks::class)->issue($person, LinkType::Reset);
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
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::SignIn);
        $handle = $this->opened(self::secretOf($issued->address));

        $this->pass('linkPresses', ['openingId' => $this->openings[$handle], 'secret' => self::secretOf($issued->address)], $handle)
            ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['secret']]]);

        $this->assertNull($this->linkOf(self::secretOf($issued->address))->used_at);
        $this->assertSame([], $this->openSessionsOf($person));
    }

    public function test_a_press_that_names_no_opening_is_refused_and_nothing_is_pressed(): void
    {
        $person = $this->people->withSignIn();
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkType::SignIn);
        $handle = $this->opened(self::secretOf($issued->address));

        foreach ([[], ['openingId' => 'not an opening']] as $body) {
            $this->callOperation('POST', self::BASE.'linkPresses', $body, $this->frontend->headers($handle, [TrustedCallerAddress::STATED_ADDRESS_HEADER => $this->statedAddress]))
                ->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument')->assertJsonStructure(['error' => ['fields' => ['openingId']]]);
        }

        $this->assertNull($this->linkOf(self::secretOf($issued->address))->used_at);
        $this->assertSame([], $this->openSessionsOf($person));
    }
}
