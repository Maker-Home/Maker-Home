<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Services\SignInPages\Passwords;
use App\Support\SecondFactorPages\ChangeReauthentication;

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

        $this->assertSame('/signIn/secondFactor/change', $this->pathOf($sent), 'A sign-in a few seconds old is not a reauthentication for the change.');
        $this->assertTrue($this->passwords()->matches($made['person'], self::PASSWORD));
        $this->browse('GET', '/signIn/secondFactor/change')->assertStatus(200)->assertSee('It counts for this one change:')->assertSee('Change your password');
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
        $change = ['currentPassword' => self::PASSWORD, 'password' => self::NEW_PASSWORD, 'passwordAgain' => self::NEW_PASSWORD];
        $this->browse('POST', '/signIn/security/password', $change);
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/secondFactor/change/recoveryCode', ['code' => $made['recoveryCodes'][0]])));
        $this->travel(ChangeReauthentication::LIFE_SECONDS + 1)->seconds();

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

    public function test_a_factor_given_for_one_change_lets_through_no_other_and_the_step_names_the_change(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithCode($made);
        $this->assertSame('/signIn/secondFactor/change', $this->pathOf($this->browse('POST', '/signIn/security/secondFactor/recoveryCodes')));
        $this->browse('GET', '/signIn/secondFactor/change')->assertSee('Generate new recovery codes in place of the ones you have');
        $back = $this->browse('POST', '/signIn/secondFactor/change/code', ['code' => $this->nextCode($made['secret'])]);
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($back), 'Back to the page the change is made on.');

        $other = $this->browse('POST', '/signIn/security/password', ['currentPassword' => self::PASSWORD, 'password' => self::NEW_PASSWORD, 'passwordAgain' => self::NEW_PASSWORD]);

        $this->assertSame('/signIn/secondFactor/change', $this->pathOf($other), 'A factor given for new recovery codes is no reauthentication for a new password.');
        $this->assertTrue($this->passwords()->matches($made['person'], self::PASSWORD));
        $this->browse('GET', '/signIn/secondFactor/change')->assertSee('Change your password');
        $codes = $this->browse('POST', '/signIn/security/secondFactor/recoveryCodes');
        $this->assertSame('/signIn/security/secondFactor/recoveryCodes', $this->pathOf($codes), 'The factor still counts for the change it was given for.');
        $this->assertSame(10, preg_match_all('#<li><code>([0-9a-z-]{23})</code></li>#', (string) $this->follow($codes)->getContent()), 'New codes were made.');
        $this->assertSame('/signIn/secondFactor/change', $this->pathOf($this->browse('POST', '/signIn/security/secondFactor/recoveryCodes')), 'And used up by it.');
    }

    public function test_a_new_password_refused_does_not_use_up_the_factor_given_for_it(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithCode($made);
        $change = ['currentPassword' => self::PASSWORD, 'password' => self::NEW_PASSWORD, 'passwordAgain' => self::NEW_PASSWORD];
        $this->browse('POST', '/signIn/security/password', $change);
        $this->browse('POST', '/signIn/secondFactor/change/code', ['code' => $this->nextCode($made['secret'])]);

        $short = $this->browse('POST', '/signIn/security/password', [...$change, 'password' => 'short', 'passwordAgain' => 'short']);

        $this->assertSame('/signIn/security', $this->pathOf($short));
        $this->assertTrue($this->passwords()->matches($made['person'], self::PASSWORD));
        $changed = $this->browse('POST', '/signIn/security/password', $change);
        $this->assertSame('/signIn/security', $this->pathOf($changed), 'The factor still counts for the change.');
        $this->assertTrue($this->passwords()->matches($made['person'], self::NEW_PASSWORD));
    }

    public function test_a_new_sign_in_address_and_each_set_up_ask_for_the_factor_and_change_nothing_until_it_is_given(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithCode($made);
        $address = $this->addressOf($made['person']);

        $moved = $this->browse('POST', '/signIn/security/signInAddress', ['currentPassword' => self::PASSWORD, 'address' => 'moved-'.bin2hex(random_bytes(3)).'@example.org']);
        $app = $this->browse('POST', '/signIn/security/secondFactor/authenticator');
        $key = $this->browse('POST', '/signIn/security/secondFactor/passkey');

        foreach ([$moved, $app, $key] as $sent) {
            $this->assertSame('/signIn/secondFactor/change', $this->pathOf($sent));
        }
        $this->assertSame($address, $this->addressOf($made['person']));
        $this->assertSame([], $this->notifier->sent, 'No link was sent to the new address.');
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($this->browse('GET', '/signIn/security/secondFactor/authenticator')), 'No app set-up waits.');
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($this->browse('GET', '/signIn/security/secondFactor/passkey')), 'No registration waits.');
        $this->assertCount(1, $this->factors->authenticatorsOf($made['person']));
    }

    public function test_an_answer_to_the_step_with_no_change_asked_for_is_not_checked(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithCode($made);

        $this->assertSame('/signIn/security', $this->pathOf($this->browse('GET', '/signIn/secondFactor/change')));
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/secondFactor/change/recoveryCode', ['code' => $made['recoveryCodes'][0]])));
        $this->assertSame(10, $this->factors->unusedRecoveryCodes($made['person']), 'The recovery code was not used up.');
    }

    public function test_a_right_code_pressed_twice_at_the_change_step_is_one_answer(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithCode($made);
        $this->browse('POST', '/signIn/security/secondFactor/recoveryCodes');
        $code = $this->nextCode($made['secret']);

        $first = $this->browse('POST', '/signIn/secondFactor/change/code', ['code' => $code]);
        $second = $this->browse('POST', '/signIn/secondFactor/change/code', ['code' => $code]);

        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($first));
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($second), 'The second press goes where the first did.');
        $this->assertSame([], $this->log->messages('warning'), 'Nothing was checked again, refused or counted.');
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
