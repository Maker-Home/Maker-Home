<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Models\People\Person;
use App\Models\SignInPages\SignInLink;
use App\Services\SignInPages\Passwords;
use App\Support\SignInPages\SignInPagesNotices;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Support\Str;

/**
 * The emailed link that proves a change on the security pages (docs/design.md SEC-59, SEC-16, API-13,
 * R91): a person with no second factor, with a password or without one, gets a link for one change; its
 * press in the browser of the session that asked lets that one change through without the password,
 * once; pressed anywhere else it allows nothing.
 */
final class SecurityLinkTest extends SignInPagesTestCase
{
    public function test_a_person_with_no_password_sets_one_with_an_emailed_link(): void
    {
        $person = $this->signedInByLink();
        $new = 'my first password here';
        $refused = $this->browse('POST', '/signIn/security/password', ['password' => $new, 'passwordAgain' => $new]);
        $this->follow($refused)->assertSee('Type your password, or get a link by email to confirm it is you.');

        $this->pressSecurityLink($person, 'password');
        $this->browse('GET', '/signIn/security')->assertStatus(200);
        $changed = $this->browse('POST', '/signIn/security/password', ['password' => $new, 'passwordAgain' => $new]);

        $this->follow($changed)->assertSee('Your password is changed.');
        $this->assertTrue($this->app->make(Passwords::class)->matches($person, $new));
    }

    public function test_a_new_password_refused_for_its_length_leaves_the_links_mark_for_a_good_one(): void
    {
        $person = $this->signedInByLink();
        $this->pressSecurityLink($person, 'password');

        $refused = $this->browse('POST', '/signIn/security/password', ['password' => 'short', 'passwordAgain' => 'short']);
        $this->follow($refused)->assertDontSee('Your password is changed.');
        $new = 'a good first password';
        $changed = $this->browse('POST', '/signIn/security/password', ['password' => $new, 'passwordAgain' => $new]);

        $this->follow($changed)->assertSee('Your password is changed.');
        $this->assertTrue($this->app->make(Passwords::class)->matches($person, $new));
    }

    public function test_a_form_sent_with_no_password_and_no_mark_counts_and_checks_nothing(): void
    {
        $person = $this->signedInByLink();
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 1);
        $this->hasher->checks = 0;
        foreach (range(1, 3) as $press) {
            $this->follow($this->browse('POST', '/signIn/security/password', ['password' => 'a good first password', 'passwordAgain' => 'a good first password']))
                ->assertSee('Type your password, or get a link by email to confirm it is you.');
        }
        $this->assertSame(0, $this->hasher->checks, 'No hash was checked.');

        $this->givePassword($person);
        $this->cookie = null;
        $this->assertSame('/signIn/security', $this->pathOf($this->signInWithPassword($this->addressOf($person))), 'Nothing was counted against the person\'s address.');
    }

    public function test_a_person_with_no_password_changes_their_sign_in_address_with_an_emailed_link(): void
    {
        $person = $this->signedInByLink();
        $new = 'by-link-'.Str::lower(Str::random(10)).'@example.org';

        $this->pressSecurityLink($person, 'signInAddress');
        $asked = $this->browse('POST', '/signIn/security/signInAddress', ['address' => $new]);
        $this->follow($asked)->assertSee('A link has been sent to the new address.');
        $this->workQueue();

        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $new));
        $this->assertSame('/signIn/addressConfirmed', $this->pathOf($this->browse('POST', '/signIn/confirmAddress')));
        $this->assertSame($new, $this->addressOf($person));
    }

    public function test_the_link_pressed_in_another_browser_allows_nothing_and_still_works_in_its_own(): void
    {
        $person = $this->signedInByLink();
        $this->browse('POST', '/signIn/security/link', ['change' => 'password']);
        $link = $this->linkSentTo(SignInPagesNotices::SECURITY_REAUTHENTICATION_LINK, $this->addressOf($person));
        [$own, $ownAddress] = [$this->cookie, $this->browserAddress];

        $this->cookie = null;
        $this->browserAddress = '2001:db8:24::2';
        $this->assertSame('/signIn/securityLink', $this->pathOf($this->browse('GET', $link)));
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', '/signIn/securityLink')), 'A browser signed in to no session is shown nothing.');
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/securityLink')));
        $this->signInAgainByLink($person);
        $this->browse('GET', $link);
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('POST', '/signIn/securityLink')), 'Nor is a browser signed in to another session of the same person.');
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/security/password', ['password' => 'from the other browser', 'passwordAgain' => 'from the other browser'])));
        $this->assertFalse($this->app->make(Passwords::class)->has($person));

        [$this->cookie, $this->browserAddress] = [$own, $ownAddress];
        $this->browse('GET', $link);
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/securityLink')));
    }

    public function test_the_mark_allows_the_one_change_it_was_asked_for_and_only_once(): void
    {
        $person = $this->signedInByLink();
        $new = 'by-link-'.Str::lower(Str::random(10)).'@example.org';
        $this->pressSecurityLink($person, 'password');

        $this->browse('POST', '/signIn/security/signInAddress', ['address' => $new]);
        $this->workQueue();
        $this->assertSame([], $this->notifier->to(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $new), 'A link for the password allows no change of address.');
        $this->browse('POST', '/signIn/security/password', ['password' => 'the first one chosen', 'passwordAgain' => 'the first one chosen']);
        $this->browse('POST', '/signIn/security/password', ['password' => 'a second one chosen', 'passwordAgain' => 'a second one chosen']);

        $this->assertTrue($this->app->make(Passwords::class)->matches($person, 'the first one chosen'));
        $this->assertFalse($this->app->make(Passwords::class)->matches($person, 'a second one chosen'), 'The mark allowed one change.');
    }

    public function test_a_person_with_no_password_begins_setting_up_a_second_factor_with_an_emailed_link(): void
    {
        $person = $this->signedInByLink();
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($this->browse('POST', '/signIn/security/secondFactor/authenticator')), 'With no password and no link, nothing begins.');

        $this->browse('POST', '/signIn/security/link', ['change' => 'secondFactor']);
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SECURITY_REAUTHENTICATION_LINK, $this->addressOf($person)));
        $this->browse('GET', '/signIn/securityLink')->assertSee('change your second factor');
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($this->browse('POST', '/signIn/securityLink')));
        $this->browse('GET', '/signIn/security/secondFactor')->assertSee('The link you opened confirms it is you');

        $this->assertSame('/signIn/security/secondFactor/authenticator', $this->pathOf($this->browse('POST', '/signIn/security/secondFactor/authenticator')));
    }

    public function test_the_mark_lasts_only_the_time_of_a_reauthentication(): void
    {
        $person = $this->signedInByLink();
        $this->pressSecurityLink($person, 'password');
        $this->travel(301)->seconds();

        $this->browse('POST', '/signIn/security/password', ['password' => 'too late to choose', 'passwordAgain' => 'too late to choose']);

        $this->assertFalse($this->app->make(Passwords::class)->has($person));
    }

    public function test_a_person_with_a_password_can_prove_with_a_link_too_and_the_page_offers_it(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));

        $page = $this->browse('GET', '/signIn/security')->assertStatus(200);
        $this->assertSame(1, substr_count((string) $page->getContent(), 'Email me a link instead of my password'), 'The password\'s way is offered once.');
        $page->assertSeeInOrder(['Change your sign-in address', 'Email me a link to change my sign-in address']);
        $this->pressSecurityLink($person, 'password');
        $this->browse('POST', '/signIn/security/password', ['password' => 'proven by my mailbox', 'passwordAgain' => 'proven by my mailbox']);

        $this->assertTrue($this->app->make(Passwords::class)->matches($person, 'proven by my mailbox'));
    }

    /**
     * A person with no password, signed in in this browser with an emailed link.
     */
    private function signedInByLink(): Person
    {
        $person = $this->people->withSignIn();
        $this->signInAgainByLink($person);

        return $person;
    }

    /**
     * Sign this browser in as a person with an emailed link.
     *
     * @param  Person  $person  The person.
     */
    private function signInAgainByLink(Person $person): void
    {
        $this->browse('POST', '/signIn/link', ['address' => $this->addressOf($person)]);
        $this->workQueue();
        $this->browse('GET', $this->linkSentTo(SignInPagesNotices::SIGN_IN_LINK, $this->addressOf($person)));
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/emailedLink')));
    }

    /**
     * Ask the security page for a link for one change and press it in this browser.
     *
     * @param  Person  $person  The person signed in.
     * @param  string  $change  The change.
     */
    private function pressSecurityLink(Person $person, string $change): void
    {
        $this->browse('POST', '/signIn/security/link', ['change' => $change]);
        $link = $this->linkSentTo(SignInPagesNotices::SECURITY_REAUTHENTICATION_LINK, $this->addressOf($person));
        $this->assertSame('/signIn/securityLink', $this->pathOf($this->browse('GET', $link)));
        $this->browse('GET', '/signIn/securityLink')->assertStatus(200)->assertSee($change === 'password' ? 'change your password' : 'change your sign-in address');
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/securityLink')));
        $this->assertNotNull((new SignInLink)->newQuery()->where('person_id', $person->id)->where('type', 'securityReauthentication')->orderByDesc('id')->firstOrFail()->used_at);
    }
}
