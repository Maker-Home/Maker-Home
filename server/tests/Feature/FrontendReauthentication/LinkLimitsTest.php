<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendReauthentication;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\SignIn\SignInFactor;
use App\Services\SignInPages\Passwords;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SignInPages\SignInPagesNotices;

/**
 * A reauthentication's emailed link through a first-party frontend (docs/design.md SEC-59, SEC-20, SEC-63, R91,
 * R96): it goes to the person's sign-in address and lands on the frontend that asked, at its page for a
 * reauthentication's link; it is counted by the browser's sign-in session, never by the address alone; it is opened
 * and pressed only in the browser signed in to the session that asked; and it never proves a person who
 * has a second factor, nor a change of one's own password or sign-in address by a person who has a
 * password, which asks the password in use.
 */
final class LinkLimitsTest extends FrontendReauthenticationTestCase
{
    public function test_a_link_sent_lands_on_the_frontend_is_opened_without_giving_and_pressed_gives_the_reauthentication(): void
    {
        $browser = $this->browser();
        $reauthenticationId = (string) $this->begin($browser)->json('id');

        $sent = $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/links");
        $link = $this->linkSentTo(SignInPagesNotices::REAUTHENTICATION_LINK, $browser['person']);
        $opened = $this->dialog($browser, '/frontendReauthentications/openedLinks', ['secret' => self::secretOf($link)]);
        $openedGaveNothing = $this->reauthentication($reauthenticationId)->given_at === null;
        $before = $browser['handle'];
        $given = $this->dialog($browser, '/frontendReauthentications/linkPresses');

        $sent->assertStatus(202);
        $this->assertSame('', (string) $sent->getContent());
        $this->assertStringStartsWith($this->frontend->origin.'/confirm/link?secret=', $link, 'The link lands on the frontend\'s page for a reauthentication\'s link.');
        $opened->assertStatus(200)->assertJsonPath('reauthenticationId', $reauthenticationId)->assertJsonPath('action', 'Register a client.');
        $this->assertTrue($openedGaveNothing, 'Opening the link gives nothing.');
        $given->assertStatus(200)->assertJsonPath('reauthenticationId', $reauthenticationId);
        $this->assertSame(SignInFactor::EmailedLink, $this->reauthentication($reauthenticationId)->given_with);
        $this->assertSame($before, $browser['handle'], 'A reauthentication given by link through a first-party frontend gives the browser no new handle.');
        $this->dialog($browser, '/frontendReauthentications/openedLinks', ['secret' => self::secretOf($link)])->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');
    }

    public function test_links_are_counted_by_the_browsers_sign_in_session_and_past_its_number_none_is_sent(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 1);
        $browser = $this->browser();
        $other = $this->browser();
        $reauthenticationId = (string) $this->begin($browser)->json('id');
        $otherReauthentication = (string) $this->begin($other)->json('id');

        $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/links")->assertStatus(202);
        $over = $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/links");
        $elsewhere = $this->dialog($other, "/frontendReauthentications/{$otherReauthentication}/links");

        $over->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertNotNull($over->headers->get('Retry-After'));
        $this->assertSame(202, $elsewhere->getStatusCode(), 'Another browser\'s session has its own number.');
        $this->assertCount(2, $this->notifier->sent);
    }

    public function test_a_person_with_a_second_factor_is_sent_no_link(): void
    {
        $browser = $this->browser(secondFactor: true);
        $reauthenticationId = (string) $this->begin($browser)->json('id');

        $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/links")->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertSame([], $this->notifier->sent);
    }

    public function test_a_change_of_ones_own_password_or_sign_in_address_by_a_person_with_a_password_is_offered_no_link_and_sent_none(): void
    {
        foreach (['changeOwnPassword', 'requestOwnSignInAddressChange'] as $operation) {
            $browser = $this->browser();
            $begun = $this->begin($browser, $operation, ['personId' => $browser['person']->public_id]);
            $reauthenticationId = (string) $begun->json('id');

            $this->assertSame(['password'], $begun->json('ways'), $operation.': the password in use, and never a link.');
            $this->assertTrue($begun->json('passwordInUse'));
            $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/links")->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking')
                ->assertJsonPath('error.message', 'This change asks for the password you use now. Confirm it with your password, not a link.');
        }
        $this->assertSame([], $this->notifier->sent, 'No link was sent.');
    }

    public function test_a_link_sent_before_the_person_had_a_password_does_not_give_a_reauthentication_that_now_asks_the_password_in_use(): void
    {
        $browser = $this->browser();
        $this->app->make(Passwords::class)->forget($browser['person']);
        $begun = $this->begin($browser, 'changeOwnPassword', ['personId' => $browser['person']->public_id]);
        $reauthenticationId = (string) $begun->json('id');
        $this->assertSame(['emailedLink'], $begun->json('ways'), 'A person with no password changes it by a link.');
        $this->dialog($browser, "/frontendReauthentications/{$reauthenticationId}/links")->assertStatus(202);
        $secret = self::secretOf($this->linkSentTo(SignInPagesNotices::REAUTHENTICATION_LINK, $browser['person']));
        $this->app->make(Passwords::class)->set($browser['person'], self::PASSWORD);
        $this->dialog($browser, '/frontendReauthentications/openedLinks', ['secret' => $secret])->assertStatus(200);

        $pressed = $this->dialog($browser, '/frontendReauthentications/linkPresses');

        $pressed->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');
        $this->assertNull($this->reauthentication($reauthenticationId)->given_at, 'Nothing was given: the password in use is asked now.');
    }

    public function test_a_link_opened_in_a_browser_not_signed_in_to_the_session_that_asked_gives_nothing(): void
    {
        $person = $this->people->withSignIn();
        $asking = $this->browser(person: $person);
        $another = $this->browser(person: $person);
        $reauthenticationId = (string) $this->begin($asking)->json('id');
        $this->dialog($asking, "/frontendReauthentications/{$reauthenticationId}/links")->assertStatus(202);
        $secret = self::secretOf($this->linkSentTo(SignInPagesNotices::REAUTHENTICATION_LINK, $person));

        $opened = $this->dialog($another, '/frontendReauthentications/openedLinks', ['secret' => $secret]);
        $pressed = $this->dialog($another, '/frontendReauthentications/linkPresses');

        $opened->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
        $pressed->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
        $this->assertNull($this->reauthentication($reauthenticationId)->given_at);
    }
}
