<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Contracts\People\SignInAddressRepository;
use App\Contracts\SignIn\SignInSessionRepository;
use App\Contracts\SignInPages\BreachedPasswords;
use App\Enums\Catalogue\HookName;
use App\Enums\SignIn\SignInFactor;
use App\Enums\SignIn\SignInSessionEnd;
use App\Models\SignIn\SignInSession;
use App\Services\SignInPages\Passwords;
use App\Support\SignInPages\SignInPagesNotices;
use Database\Fixtures\CallerFixture;
use Illuminate\Support\Str;
use Tests\Support\SignInPages\KnownBreaches;

/**
 * The security page (docs/design.md API-13, R37, SEC-20, SEC-21, MEM-21): a browser not signed in signs in
 * first and comes back; a new password asks for the one in use, ends every other browser's session and
 * keeps this one; a new sign-in address asks for the password, is confirmed from the new address and
 * names this session; the way back is offered only to an address the client registered exactly; and
 * signing out ends the browser's session.
 */
final class SecurityPageTest extends SignInPagesTestCase
{
    public function test_a_new_password_known_to_be_breached_is_refused_and_not_set(): void
    {
        $this->swap(BreachedPasswords::class, new KnownBreaches(['a password made public long ago']));
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));

        $refused = $this->browse('POST', '/signIn/security/password', ['currentPassword' => self::PASSWORD, 'password' => 'a password made public long ago', 'passwordAgain' => 'a password made public long ago']);

        $this->follow($refused)->assertSee('made public');
        $this->assertTrue($this->app->make(Passwords::class)->matches($person, self::PASSWORD), 'The password is unchanged.');
    }

    public function test_a_browser_not_signed_in_signs_in_first_and_comes_back(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);

        $sent = $this->browse('GET', '/signIn/security');
        $this->assertSame('/signIn', $this->pathOf($sent));
        $signedIn = $this->signInWithPassword($this->addressOf($person));

        $this->assertSame('/signIn/security', $this->pathOf($signedIn));
        $this->follow($signedIn)->assertStatus(200)->assertSee($this->addressOf($person));
    }

    public function test_a_new_password_needs_the_one_in_use_and_ends_every_other_session_but_this_one(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $other = $this->app->make(SignInSessionRepository::class)->start($person, SignInFactor::Password, CallerFixture::DEVICE, CallerFixture::ADDRESS);
        $this->signInWithPassword($this->addressOf($person));
        $this->assertCount(2, $this->openSessionsOf($person));
        $new = 'a new password long enough';

        $wrong = $this->browse('POST', '/signIn/security/password', ['currentPassword' => 'not the one in use', 'password' => $new, 'passwordAgain' => $new]);
        $this->follow($wrong)->assertSee('That is not your password.');
        $this->assertCount(2, $this->openSessionsOf($person));
        $changed = $this->browse('POST', '/signIn/security/password', ['currentPassword' => self::PASSWORD, 'password' => $new, 'passwordAgain' => $new]);

        $this->follow($changed)->assertSee('Your password is changed.');
        $this->assertTrue($this->app->make(Passwords::class)->matches($person, $new));
        $this->assertSame(SignInSessionEnd::PasswordChanged, (new SignInSession)->newQuery()->whereKey($other->id)->firstOrFail()->end_reason);
        $this->assertCount(1, $this->openSessionsOf($person), 'This browser stays signed in.');
        $this->assertContains([HookName::PasswordChanged, ['personId' => $person->public_id], []], $this->hooks->announced);
    }

    public function test_a_new_sign_in_address_is_confirmed_from_that_address_naming_this_session(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $session = $this->openSessionsOf($person)[0];
        $old = $this->addressOf($person);
        $new = 'moved-'.Str::lower(Str::random(10)).'@example.org';

        $asked = $this->browse('POST', '/signIn/security/signInAddress', ['currentPassword' => self::PASSWORD, 'address' => $new]);
        $this->follow($asked)->assertSee('A link has been sent to the new address.');
        $this->assertSame($old, $this->addressOf($person), 'Nothing changes before it is confirmed.');
        $this->workQueue();
        $link = $this->linkSentTo(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $new);
        $this->assertSame([], $this->notifier->to(SignInPagesNotices::SIGN_IN_ADDRESS_LINK, $old));
        $this->cookie = null;
        $this->follow($this->browse('GET', $link))->assertSee($new);
        $confirmed = $this->browse('POST', '/signIn/confirmAddress');

        $this->assertSame('/signIn/addressConfirmed', $this->pathOf($confirmed));
        $this->assertSame($new, $this->app->make(SignInAddressRepository::class)->findForPerson($person)?->value);
        $announced = array_values(array_filter($this->hooks->announced, static fn (array $hook): bool => $hook[0] === HookName::SignInAddressChanged));
        $this->assertNotEmpty($announced);
        $hook = $announced[count($announced) - 1][1];
        $this->assertArrayNotHasKey('signInSessionId', $hook, 'The hook every subscriber receives names no session.');
        $this->assertSame($session->id, $this->app->make(SignInAddressRepository::class)->findChange((string) ($hook['signInAddressChangeId'] ?? ''))?->sign_in_session_id, 'The change records the session it was asked in.');
        $this->assertSame('/signIn/linkNotWorking', $this->pathOf($this->browse('GET', $link)));
    }

    public function test_a_wrong_password_asks_no_new_address(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));

        $this->browse('POST', '/signIn/security/signInAddress', ['currentPassword' => 'not the one in use', 'address' => 'elsewhere-'.Str::lower(Str::random(8)).'@example.org']);

        $this->assertSame(0, $this->waitingJobs());
    }

    public function test_the_way_back_is_offered_only_to_an_address_the_client_registered_exactly(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $client = $this->callers->client();
        $this->signInWithPassword($this->addressOf($person));

        $exact = $this->browse('GET', '/signIn/security?'.http_build_query(['client' => $client['client']->public_id, 'returnAddress' => $client['returnAddress']]));
        $other = $this->browse('GET', '/signIn/security?'.http_build_query(['client' => $client['client']->public_id, 'returnAddress' => $client['returnAddress'].'/elsewhere']));
        $unknownField = $this->browse('GET', '/signIn/security?'.http_build_query(['client' => $client['client']->public_id, 'next' => 'https://elsewhere.example.org']));

        $exact->assertStatus(200)->assertSee('Back to '.$client['client']->name)->assertSee($client['returnAddress']);
        $other->assertStatus(200)->assertDontSee('Back to');
        $this->assertSame('/signIn/security', $this->pathOf($unknownField));
    }

    public function test_signing_out_ends_the_browser_s_session_and_only_it(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $other = $this->app->make(SignInSessionRepository::class)->start($person, SignInFactor::Password, CallerFixture::DEVICE, CallerFixture::ADDRESS);
        $this->signInWithPassword($this->addressOf($person));
        $mine = $this->openSessionsOf($person)[1];
        $this->browse('GET', '/signIn/signOut')->assertStatus(200)->assertSee('Press the button to sign out');

        $signedOut = $this->browse('POST', '/signIn/signOut');

        $this->follow($signedOut)->assertSee('You are signed out on this browser.');
        $this->assertSame(SignInSessionEnd::SignedOut, (new SignInSession)->newQuery()->whereKey($mine->id)->firstOrFail()->end_reason);
        $this->assertNull((new SignInSession)->newQuery()->whereKey($other->id)->firstOrFail()->ended_at);
        $this->assertSame('/signIn', $this->pathOf($this->browse('GET', '/signIn/security')));
    }
}
