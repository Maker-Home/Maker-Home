<?php

declare(strict_types=1);

namespace Tests\Feature\SignInPages;

use App\Models\SecondFactor\Passkey;
use App\Services\SecondFactor\PasskeySignIns;
use App\Services\SignInPages\SignInFlows;
use Illuminate\Support\Facades\DB;
use Tests\Feature\SecondFactorPages\SecondFactorPagesTestCase;

/**
 * Signing in with a passkey alone on the server's own sign-in page (docs/design.md SEC-70, SEC-16): the
 * page offers Sign in with a passkey first, with a challenge for its one script, then "or", the address
 * field that lets the browser offer passkeys in its autofill, the password, Sign in and the two links;
 * a right answer signs the browser in whole and a wrong one comes back to the page in the one way. On a
 * page reached by an IP address no passkey is offered. The emailed link's form is a page of its own.
 */
final class PasskeySignInPageTest extends SecondFactorPagesTestCase
{
    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        $this->app->forgetInstance(PasskeySignIns::class);
    }

    public function test_the_page_offers_a_passkey_first_then_the_password_and_the_two_links(): void
    {
        $page = $this->browse('GET', '/signIn');

        $page->assertStatus(200);
        $page->assertSeeInOrder(['Sign in with a passkey', 'or', 'Email address', 'Password', 'Sign in', 'Forgot your password?', 'Email me a sign-in link']);
        $page->assertSee('autocomplete="username webauthn"', false);
        $page->assertSee('data-passkey="signIn"', false);
        $page->assertSee('<button type="submit" disabled data-passkey-button>', false);
        $page->assertSee('data-testid="passkey-needs-script"', false);
        $page->assertSee('href="/signIn/link"', false);
        $page->assertDontSee('With a link sent to your email');
        $options = $this->passkeyOptionsOn($page);
        $this->assertSame('required', $options['userVerification'] ?? null);
        $this->assertSame([], $options['allowCredentials'] ?? []);
    }

    public function test_a_page_reached_by_an_ip_address_offers_no_passkey(): void
    {
        $page = $this->browse('GET', 'http://192.0.2.1/signIn');

        $page->assertStatus(200)->assertDontSee('Sign in with a passkey')->assertDontSee('data-passkey=', false);
        $page->assertSee('Email address');
    }

    public function test_the_emailed_links_form_is_a_page_of_its_own(): void
    {
        $page = $this->browse('GET', '/signIn/link');

        $page->assertStatus(200)->assertSee('Email me a sign-in link')->assertSee('action="/signIn/link"', false)->assertSee('Send me a sign-in link');
        $this->assertSame('/signIn/linkSent', $this->pathOf($this->browse('POST', '/signIn/link', ['address' => 'someone-'.bin2hex(random_bytes(4)).'@example.org'])));
    }

    public function test_a_right_passkey_signs_the_browser_in_with_no_second_factor_asked(): void
    {
        $made = $this->withPasskey();
        $options = $this->passkeyOptionsOn($this->browse('GET', '/signIn'));

        $signedIn = $this->browse('POST', '/signIn/passkey', ['answer' => $made['device']->answer($options)]);

        $this->assertSame('/signIn/security', $this->pathOf($signedIn));
        $sessions = $this->sessionsOf($made['person']);
        $this->assertCount(1, $sessions);
        $this->assertNotNull($sessions[0]->passkey_proven_at);
        $this->assertNotNull($sessions[0]->secondFactorProvenAt());
    }

    public function test_the_security_page_says_beside_an_older_passkey_that_it_is_a_second_factor_only(): void
    {
        $made = $this->withPasskey();
        $options = $this->passkeyOptionsOn($this->browse('GET', '/signIn'));
        $this->browse('POST', '/signIn/passkey', ['answer' => $made['device']->answer($options)]);
        $this->browse('GET', '/signIn/security/secondFactor')->assertStatus(200)->assertDontSee('data-testid="passkey-second-factor-only"', false);
        $passkey = (new Passkey)->newQuery()->where('person_id', $made['person']->id)->firstOrFail();
        DB::transaction(static fn (): bool => $passkey->forceFill(['registered_with_user_verification' => null, 'discoverable' => null])->save());

        $page = $this->browse('GET', '/signIn/security/secondFactor');

        $page->assertStatus(200)->assertSee('This one works as a second factor only. A passkey you add now signs you in by itself.');
    }

    public function test_a_wrong_passkey_comes_back_to_the_page_in_the_one_way(): void
    {
        $made = $this->withPasskey();
        $options = $this->passkeyOptionsOn($this->browse('GET', '/signIn'));
        $made['device']->verifiesPerson = false;

        $refused = $this->browse('POST', '/signIn/passkey', ['answer' => $made['device']->answer($options)]);

        $this->assertSame('/signIn', $this->pathOf($refused));
        $this->follow($refused)->assertSee(SignInFlows::PASSKEY_REFUSED);
        $this->assertSame([], $this->sessionsOf($made['person']));
    }
}
