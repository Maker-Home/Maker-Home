<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Services\SignInPages\Passwords;
use App\Support\SecondFactorPages\ChangeProof;

/**
 * The second factor before a change on the security page (docs/design.md SEC-59: each time, SEC-2): a
 * person who has one changes nothing there with their password alone. The change sends them to the step,
 * their factor given there counts for one change in a few minutes, and the next change asks for it again.
 * A mistyped password does not use it up.
 */
final class ChangeStepTest extends SecondFactorPagesTestCase
{
    /** A new password, long enough for any account. */
    private const string NEW_PASSWORD = 'another long enough password';

    public function test_a_password_change_needs_the_second_factor_given_for_it_each_time(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithCode($made);
        $change = ['currentPassword' => self::PASSWORD, 'password' => self::NEW_PASSWORD, 'passwordAgain' => self::NEW_PASSWORD];

        $sent = $this->browse('POST', '/signIn/security/password', $change);

        $this->assertSame('/signIn/secondFactor/change', $this->pathOf($sent), 'A sign-in a few seconds old is not a proof for the change.');
        $this->assertTrue($this->passwords()->matches($made['person'], self::PASSWORD));
        $this->browse('GET', '/signIn/secondFactor/change')->assertStatus(200)->assertSee('It counts for one change.');
        $wrong = $this->browse('POST', '/signIn/secondFactor/change/code', ['code' => $this->wrongCode($made['secret'])]);
        $this->assertSame('/signIn/secondFactor/change', $this->pathOf($wrong));
        $back = $this->browse('POST', '/signIn/secondFactor/change/code', ['code' => $this->nextCode($made['secret'])]);
        $this->assertSame('/signIn/security', $this->pathOf($back));
        $this->follow($back)->assertSee('Now make your change');

        $mistyped = $this->browse('POST', '/signIn/security/password', [...$change, 'currentPassword' => 'not the password at all']);
        $this->assertSame('/signIn/security', $this->pathOf($mistyped));
        $changed = $this->browse('POST', '/signIn/security/password', $change);

        $this->assertSame('/signIn/security', $this->pathOf($changed));
        $this->assertTrue($this->passwords()->matches($made['person'], self::NEW_PASSWORD));
        $again = $this->browse('POST', '/signIn/security/password', [...$change, 'currentPassword' => self::NEW_PASSWORD, 'password' => self::PASSWORD, 'passwordAgain' => self::PASSWORD]);
        $this->assertSame('/signIn/secondFactor/change', $this->pathOf($again), 'The factor counted for one change.');
        $this->assertTrue($this->passwords()->matches($made['person'], self::NEW_PASSWORD));
    }

    public function test_the_factor_given_for_a_change_runs_out_and_counts_only_in_its_own_sign_in_session(): void
    {
        $made = $this->withAuthenticator();
        $session = $this->signInWithCode($made);
        $this->browse('POST', '/signIn/secondFactor/change/recoveryCode', ['code' => $made['recoveryCodes'][0]]);
        $this->travel(ChangeProof::LIFE_SECONDS + 1)->seconds();

        $late = $this->browse('POST', '/signIn/security/password', ['currentPassword' => self::PASSWORD, 'password' => self::NEW_PASSWORD, 'passwordAgain' => self::NEW_PASSWORD]);

        $this->assertSame('/signIn/secondFactor/change', $this->pathOf($late));
        $this->assertTrue($this->passwords()->matches($made['person'], self::PASSWORD));
        $this->browse('POST', '/signIn/secondFactor/change/recoveryCode', ['code' => $made['recoveryCodes'][1]]);
        $this->signInWithPassword($this->addressOf($made['person']));
        $this->browse('POST', '/signIn/secondFactor/recoveryCode', ['code' => $made['recoveryCodes'][2]]);
        $sessions = $this->sessionsOf($made['person']);
        $this->assertCount(1, $sessions);
        $this->assertNotSame($session->id, $sessions[0]->id, 'The browser signed in again, in a new sign-in session.');

        $elsewhere = $this->browse('POST', '/signIn/security/password', ['currentPassword' => self::PASSWORD, 'password' => self::NEW_PASSWORD, 'passwordAgain' => self::NEW_PASSWORD]);

        $this->assertSame('/signIn/secondFactor/change', $this->pathOf($elsewhere), 'A factor given for a change in one sign-in session does not count in another.');
        $this->assertTrue($this->passwords()->matches($made['person'], self::PASSWORD));
    }

    public function test_the_step_before_a_change_needs_a_signed_in_browser(): void
    {
        $made = $this->withAuthenticator();

        $this->assertSame('/signIn', $this->pathOf($this->browse('GET', '/signIn/secondFactor/change')));
        $this->assertSame('/signIn', $this->pathOf($this->browse('POST', '/signIn/secondFactor/change/code', ['code' => $this->nextCode($made['secret'])])));
    }

    /**
     * The passwords service.
     */
    private function passwords(): Passwords
    {
        return $this->app->make(Passwords::class);
    }
}
