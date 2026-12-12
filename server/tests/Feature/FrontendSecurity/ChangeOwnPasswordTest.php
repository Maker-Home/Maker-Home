<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSecurity;

use App\Enums\Catalogue\HookName;
use App\Enums\SignInPages\PasswordCheck;
use App\Models\People\Person;
use App\Services\SignInPages\Passwords;
use App\Services\SignInPages\Reauthenticating;

/**
 * The operation changeOwnPassword (docs/design.md SEC-20, SEC-21, SEC-59, R94, R99): a person signed in
 * through a first-party frontend changes their password, with a reauthentication each time that, for a person
 * who has a password, is given only with the password in use. The new password is judged before the reauthentication
 * is looked at, so one refused uses up no reauthentication. The change ends every other browser's sign-in session of
 * the person, keeps this one, and announces `password.changed`; the answer is not to be stored.
 */
final class ChangeOwnPasswordTest extends FrontendSecurityTestCase
{
    /** The new password the tests choose. */
    private const string NEW_PASSWORD = 'a new password of several plain words';

    public function test_a_proven_change_sets_the_password_ends_the_other_browsers_and_keeps_this_one(): void
    {
        $browser = $this->throughFrontend();
        $elsewhere = $this->callers->signedIn($browser['person']);
        $path = $this->pathOf($browser['person'], 'password');

        $unproven = $this->callOperation('PUT', $path, ['password' => self::NEW_PASSWORD], $browser['headers']);
        $unchanged = $this->check($browser['person'], self::PASSWORD);
        $this->proven($browser['session'], 'changeOwnPassword', $browser['person']);
        $changed = $this->callOperation('PUT', $path, ['password' => self::NEW_PASSWORD], $browser['headers']);
        $again = $this->callOperation('PUT', $path, ['password' => 'yet another password of plain words'], $browser['headers']);

        $unproven->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame(PasswordCheck::Right, $unchanged, 'Nothing changed without the reauthentication.');
        $changed->assertStatus(204);
        $this->assertSame('no-store', $changed->headers->get('Cache-Control'));
        $this->assertSame($browser['handle'], $this->handleOf($changed), 'The browser keeps its handle.');
        $again->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertSame(PasswordCheck::Right, $this->check($browser['person'], self::NEW_PASSWORD));
        $this->assertSame(PasswordCheck::Wrong, $this->check($browser['person'], self::PASSWORD));
        $this->assertNotNull($this->stored($elsewhere['session'])->ended_at, 'Every other browser is signed out.');
        $this->assertNull($this->stored($browser['session'])->ended_at, 'This browser stays signed in.');
        $this->callOperation('GET', $this->pathOf($browser['person'], 'signInSecurity'), headers: $browser['headers'])->assertStatus(200);
        $this->assertSame([['personId' => $browser['person']->public_id]], $this->announcedOf(HookName::PasswordChanged));
    }

    public function test_a_password_refused_is_malformed_naming_it_before_the_reauthentication_and_leaves_the_reauthentication_to_be_used(): void
    {
        $browser = $this->throughFrontend();
        $path = $this->pathOf($browser['person'], 'password');

        $beforeAnyReauthentication = $this->callOperation('PUT', $path, ['password' => 'short'], $browser['headers']);
        $this->proven($browser['session'], 'changeOwnPassword', $browser['person']);
        $refused = $this->callOperation('PUT', $path, ['password' => 'short'], $browser['headers']);
        $tooLong = $this->callOperation('PUT', $path, ['password' => str_repeat('a', Passwords::GREATEST_LENGTH + 1)], $browser['headers']);
        $changed = $this->callOperation('PUT', $path, ['password' => self::NEW_PASSWORD], $browser['headers']);

        foreach (['before any reauthentication' => $beforeAnyReauthentication, 'with the reauthentication' => $refused, 'too long' => $tooLong] as $case => $response) {
            $response->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
            $this->assertSame(['password'], array_keys((array) $response->json('error.fields')), $case);
        }
        $this->assertStringContainsString('at least', (string) $refused->json('error.fields.password'));
        $changed->assertStatus(204);
        $this->assertSame(PasswordCheck::Right, $this->check($browser['person'], self::NEW_PASSWORD), 'The reauthentication the refused calls left was used by the right one.');
    }

    public function test_the_reauthentication_asks_the_password_in_use_and_a_reauthentication_given_with_it_lets_the_change_through(): void
    {
        $browser = $this->throughFrontend(secondFactor: false);
        $path = $this->pathOf($browser['person'], 'password');
        $reauthentication = $this->askReauthentication($browser['session'], 'changeOwnPassword', $browser['person']);

        [$wrong, $sameHandle] = $this->grantByPassword($browser['handle'], $reauthentication, 'not the password in use');
        $refused = $this->callOperation('PUT', $path, ['password' => self::NEW_PASSWORD], $this->underHandle($browser, $sameHandle));
        [$given, $newHandle] = $this->grantByPassword($sameHandle, $reauthentication, self::PASSWORD);
        $changed = $this->callOperation('PUT', $path, ['password' => self::NEW_PASSWORD], $this->underHandle($browser, $newHandle));

        $this->assertTrue($this->app->make(Reauthenticating::class)->asksPasswordInUse($reauthentication), 'The reauthentication of this operation asks the password in use.');
        $this->assertFalse($wrong->isGranted());
        $refused->assertStatus(403)->assertJsonPath('error.code', 'reauthenticationNeeded');
        $this->assertTrue($given->isGranted());
        $this->assertSame($sameHandle, $newHandle, 'A reauthentication given through a first-party frontend gives the browser no new handle.');
        $changed->assertStatus(204);
        $this->assertSame(PasswordCheck::Right, $this->check($browser['person'], self::NEW_PASSWORD));
    }

    public function test_an_undeclared_field_is_refused_and_changes_nothing(): void
    {
        $browser = $this->throughFrontend();
        $this->proven($browser['session'], 'changeOwnPassword', $browser['person']);

        $response = $this->callOperation('PUT', $this->pathOf($browser['person'], 'password'), ['password' => self::NEW_PASSWORD, 'currentPassword' => self::PASSWORD], $browser['headers']);

        $response->assertStatus(400)->assertJsonPath('error.code', 'invalidArgument');
        $this->assertSame(['currentPassword'], array_keys((array) $response->json('error.fields')));
        $this->assertSame(PasswordCheck::Right, $this->check($browser['person'], self::PASSWORD));
    }

    /**
     * What a password is for a person now.
     *
     * @param  Person  $person  The person.
     * @param  string  $password  The password.
     */
    private function check(Person $person, string $password): PasswordCheck
    {
        return $this->app->make(Passwords::class)->check($person, $password);
    }

    /**
     * What each announcement of one hook was about.
     *
     * @param  HookName  $hook  The hook.
     * @return list<array<string, string|int|bool|null>>
     */
    private function announcedOf(HookName $hook): array
    {
        $about = [];
        foreach ($this->hooks->announced as [$name, $facts]) {
            if ($name === $hook) {
                $about[] = $facts;
            }
        }

        return $about;
    }
}
