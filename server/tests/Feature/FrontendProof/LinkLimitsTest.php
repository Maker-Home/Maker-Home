<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendProof;

use App\Enums\Catalogue\RateLimitClass;
use App\Enums\SignIn\SignInFactor;
use App\Services\SignInPages\Passwords;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\SignInPages\SignInPagesNotices;

/**
 * A fresh proof's emailed link through a first-party frontend (docs/design.md SEC-59, SEC-20, SEC-63, R91,
 * R96): it goes to the person's sign-in address and lands on the frontend that asked, at its page for a
 * proof's link; it is counted by the browser's sign-in session, never by the address alone; it is opened
 * and pressed only in the browser signed in to the session that asked; and it never proves a person who
 * has a second factor, nor a change of one's own password or sign-in address by a person who has a
 * password, which asks the password in use.
 */
final class LinkLimitsTest extends FrontendProofTestCase
{
    public function test_a_link_sent_lands_on_the_frontend_is_opened_without_giving_and_pressed_gives_the_proof(): void
    {
        $browser = $this->browser();
        $proofId = (string) $this->begin($browser)->json('id');

        $sent = $this->dialog($browser, "/frontendProofs/{$proofId}/links");
        $link = $this->linkSentTo(SignInPagesNotices::FRESH_PROOF_LINK, $browser['person']);
        $opened = $this->dialog($browser, '/frontendProofs/openedLinks', ['secret' => self::secretOf($link)]);
        $openedGaveNothing = $this->proof($proofId)->given_at === null;
        $before = $browser['handle'];
        $given = $this->dialog($browser, '/frontendProofs/linkPresses');

        $sent->assertStatus(202);
        $this->assertSame('', (string) $sent->getContent());
        $this->assertStringStartsWith($this->frontend->origin.'/confirm/link?secret=', $link, 'The link lands on the frontend\'s page for a proof\'s link.');
        $opened->assertStatus(200)->assertJsonPath('freshProofId', $proofId)->assertJsonPath('action', 'Register a client.');
        $this->assertTrue($openedGaveNothing, 'Opening the link gives nothing.');
        $given->assertStatus(200)->assertJsonPath('freshProofId', $proofId);
        $this->assertSame(SignInFactor::EmailedLink, $this->proof($proofId)->given_with);
        $this->assertSame($before, $browser['handle'], 'A proof given by link through a first-party frontend gives the browser no new handle.');
        $this->dialog($browser, '/frontendProofs/openedLinks', ['secret' => self::secretOf($link)])->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');
    }

    public function test_links_are_counted_by_the_browsers_sign_in_session_and_past_its_number_none_is_sent(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 1);
        $browser = $this->browser();
        $other = $this->browser();
        $proofId = (string) $this->begin($browser)->json('id');
        $otherProof = (string) $this->begin($other)->json('id');

        $this->dialog($browser, "/frontendProofs/{$proofId}/links")->assertStatus(202);
        $over = $this->dialog($browser, "/frontendProofs/{$proofId}/links");
        $elsewhere = $this->dialog($other, "/frontendProofs/{$otherProof}/links");

        $over->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertNotNull($over->headers->get('Retry-After'));
        $this->assertSame(202, $elsewhere->getStatusCode(), 'Another browser\'s session has its own number.');
        $this->assertCount(2, $this->notifier->sent);
    }

    public function test_a_person_with_a_second_factor_is_sent_no_link(): void
    {
        $browser = $this->browser(secondFactor: true);
        $proofId = (string) $this->begin($browser)->json('id');

        $this->dialog($browser, "/frontendProofs/{$proofId}/links")->assertStatus(403)->assertJsonPath('error.code', 'secondFactorNeeded');
        $this->assertSame([], $this->notifier->sent);
    }

    public function test_a_change_of_ones_own_password_or_sign_in_address_by_a_person_with_a_password_is_offered_no_link_and_sent_none(): void
    {
        foreach (['changeOwnPassword', 'requestOwnSignInAddressChange'] as $operation) {
            $browser = $this->browser();
            $begun = $this->begin($browser, $operation, ['personId' => $browser['person']->public_id]);
            $proofId = (string) $begun->json('id');

            $this->assertSame(['password'], $begun->json('ways'), $operation.': the password in use, and never a link.');
            $this->assertTrue($begun->json('passwordInUse'));
            $this->dialog($browser, "/frontendProofs/{$proofId}/links")->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking')
                ->assertJsonPath('error.message', 'This change asks for the password you use now. Confirm it with your password, not a link.');
        }
        $this->assertSame([], $this->notifier->sent, 'No link was sent.');
    }

    public function test_a_link_sent_before_the_person_had_a_password_does_not_give_a_proof_that_now_asks_the_password_in_use(): void
    {
        $browser = $this->browser();
        $this->app->make(Passwords::class)->forget($browser['person']);
        $begun = $this->begin($browser, 'changeOwnPassword', ['personId' => $browser['person']->public_id]);
        $proofId = (string) $begun->json('id');
        $this->assertSame(['emailedLink'], $begun->json('ways'), 'A person with no password changes it by a link.');
        $this->dialog($browser, "/frontendProofs/{$proofId}/links")->assertStatus(202);
        $secret = self::secretOf($this->linkSentTo(SignInPagesNotices::FRESH_PROOF_LINK, $browser['person']));
        $this->app->make(Passwords::class)->set($browser['person'], self::PASSWORD);
        $this->dialog($browser, '/frontendProofs/openedLinks', ['secret' => $secret])->assertStatus(200);

        $pressed = $this->dialog($browser, '/frontendProofs/linkPresses');

        $pressed->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');
        $this->assertNull($this->proof($proofId)->given_at, 'Nothing was given: the password in use is asked now.');
    }

    public function test_a_link_opened_in_a_browser_not_signed_in_to_the_session_that_asked_gives_nothing(): void
    {
        $person = $this->people->withSignIn();
        $asking = $this->browser(person: $person);
        $another = $this->browser(person: $person);
        $proofId = (string) $this->begin($asking)->json('id');
        $this->dialog($asking, "/frontendProofs/{$proofId}/links")->assertStatus(202);
        $secret = self::secretOf($this->linkSentTo(SignInPagesNotices::FRESH_PROOF_LINK, $person));

        $opened = $this->dialog($another, '/frontendProofs/openedLinks', ['secret' => $secret]);
        $pressed = $this->dialog($another, '/frontendProofs/linkPresses');

        $opened->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
        $pressed->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
        $this->assertNull($this->proof($proofId)->given_at);
    }
}
