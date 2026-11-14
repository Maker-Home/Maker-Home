<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Enums\SignInPages\LinkKind;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\SignInLinks;
use App\Support\SignInPages\SignInPagesNotices;

/**
 * The operation setPasswordFromLink (docs/design.md SEC-20, SEC-21, R141): the reset link a browser
 * opened sets the password chosen, ends the person's other browsers' sign-ins and signs this browser in
 * with a new handle; a password the account does not take is `malformed` naming `password`, with nothing
 * changed and the link still unused; a browser with no reset link open is `linkNotWorking`; and a field
 * the operation does not declare is refused.
 */
final class SetPasswordFromLinkTest extends FrontendSignInLinksTestCase
{
    public function test_a_password_is_set_the_other_sign_ins_end_and_the_browser_is_signed_in(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $elsewhere = $this->callers->signedIn($person, secondFactor: false)['session'];
        $secret = $this->linkFor($this->addressOf($person), 'passwordReset', SignInPagesNotices::RESET_LINK);
        $handle = $this->opened($secret);

        $response = $this->pass('newPasswords', ['password' => 'a long enough new password'], $handle);

        $response->assertStatus(200);
        $this->assertSame(['state' => 'signedIn'], $response->json());
        $this->assertNotSame($handle, $this->handleOf($response));
        $this->assertTrue($this->app->make(Passwords::class)->matches($person, 'a long enough new password'));
        $this->assertNotNull($this->linkOf($secret)->used_at);
        $open = $this->openSessionsOf($person);
        $this->assertCount(1, $open);
        $this->assertNotSame($elsewhere->id, $open[0]->id, 'The browser elsewhere is signed out.');
    }

    public function test_a_password_the_account_does_not_take_is_malformed_naming_it_and_nothing_changes(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkKind::Reset);
        $handle = $this->opened(self::secretOf($issued->address));

        $refused = $this->pass('newPasswords', ['password' => 'short'], $handle);

        $refused->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['password']]]);
        $this->assertStringContainsString('at least', (string) $refused->json('error.fields.password'));
        $this->assertTrue($this->app->make(Passwords::class)->matches($person, self::PASSWORD), 'Nothing changed.');
        $this->assertNull($this->linkOf(self::secretOf($issued->address))->used_at);
        $this->pass('newPasswords', ['password' => 'a long enough new password'], $this->handleOf($refused))->assertStatus(200)->assertJsonPath('state', 'signedIn');
    }

    public function test_a_browser_with_no_reset_link_open_is_answered_link_not_working(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $signIn = $this->app->make(SignInLinks::class)->issue($person, LinkKind::SignIn);
        $withSignIn = $this->opened(self::secretOf($signIn->address));

        foreach ([$this->pass('newPasswords', ['password' => 'a long enough new password'], $withSignIn), $this->pass('newPasswords', ['password' => 'a long enough new password'])] as $answer) {
            $answer->assertStatus(422)->assertJsonPath('error.code', 'linkNotWorking');
        }
        $this->assertTrue($this->app->make(Passwords::class)->matches($person, self::PASSWORD));
        $this->assertSame([], $this->openSessionsOf($person));
    }

    public function test_an_undeclared_input_field_is_refused_and_nothing_changes(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $issued = $this->app->make(SignInLinks::class)->issue($person, LinkKind::Reset);
        $handle = $this->opened(self::secretOf($issued->address));

        $this->pass('newPasswords', ['password' => 'a long enough new password', 'passwordAgain' => 'a long enough new password'], $handle)
            ->assertStatus(400)->assertJsonPath('error.code', 'malformed')->assertJsonStructure(['error' => ['fields' => ['passwordAgain']]]);

        $this->assertTrue($this->app->make(Passwords::class)->matches($person, self::PASSWORD));
        $this->assertNull($this->linkOf(self::secretOf($issued->address))->used_at);
    }
}
