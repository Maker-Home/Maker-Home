<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Enums\Catalogue\HookName;
use App\Models\People\Person;
use App\Models\SecondFactor\Passkey;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * Setting up and removing a second factor on the security pages (docs/design.md SEC-2, SEC-59, NTF-9):
 * an authenticator app counts only once its first code is confirmed, and its secret is shown only while
 * it is set up; a passkey is registered from the browser's answer; recovery codes are shown once and can
 * be replaced; a removal asks for the second factor first; each change is announced for the security
 * notices; and no secret or code is in a log line, an audit entry or a later page.
 */
final class FactorsPageTest extends SecondFactorPagesTestCase
{
    public function test_an_authenticator_app_counts_only_once_its_first_code_is_confirmed_and_its_secret_is_shown_only_then(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $this->browse('GET', '/signIn/security')->assertSee('/signIn/security/secondFactor');
        $this->browse('GET', '/signIn/security/secondFactor')->assertStatus(200)->assertSee('Set up an authenticator app');

        $wrongPassword = $this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => 'not the password at all']);
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($wrongPassword));
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($this->browse('GET', '/signIn/security/secondFactor/authenticator')), 'Nothing waits without the proof.');
        $begun = $this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => self::PASSWORD]);
        $this->assertSame('/signIn/security/secondFactor/authenticator', $this->pathOf($begun));
        $page = $this->follow($begun);
        $page->assertStatus(200);
        $html = (string) $page->getContent();
        $this->assertSame(1, preg_match('#<code data-testid="secret">([A-Z2-7 ]+)</code>#', $html, $shown));
        $secret = str_replace(' ', '', ($shown[1] ?? ''));
        $this->assertSame(1, preg_match('#<svg [^>]*role="img"[^>]*><path fill="currentColor" d="M[0-9 hvMz-]+"/></svg>#', $html), 'The QR code is drawn inline.');
        $this->assertStringNotContainsString('style=', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertFalse($this->factors->isSetUp($person), 'Nothing counts before the first code.');
        $this->signInStepIsNotAsked($person);

        $wrong = $this->browse('POST', '/signIn/security/secondFactor/authenticator/confirm', ['name' => 'Phone', 'code' => $this->wrongCode($secret)]);
        $this->assertSame('/signIn/security/secondFactor/authenticator', $this->pathOf($wrong));
        $this->assertFalse($this->factors->isSetUp($person));
        $confirmed = $this->browse('POST', '/signIn/security/secondFactor/authenticator/confirm', ['name' => 'Phone', 'code' => $this->codes->getCurrentOtp($secret)]);

        $this->assertSame('/signIn/security/secondFactor/recoveryCodes', $this->pathOf($confirmed));
        $this->assertTrue($this->factors->isSetUp($person));
        $codesPage = $this->follow($confirmed);
        $this->assertSame(10, preg_match_all('#<li><code>([0-9a-z-]{23})</code></li>#', (string) $codesPage->getContent(), $codes));
        $this->assertSame([['personId' => $person->public_id, 'factor' => 'authenticatorCode']], $this->announced(HookName::SecondFactorSetUp), 'The person is told, through the security notice.');
        $later = [
            (string) $this->browse('GET', '/signIn/security/secondFactor/recoveryCodes')->getContent(),
            (string) $this->browse('GET', '/signIn/security/secondFactor/authenticator')->getContent(),
            (string) $this->follow($this->browse('GET', '/signIn/security/secondFactor/authenticator'))->getContent(),
            (string) $this->browse('GET', '/signIn/security')->getContent(),
        ];
        $this->assertNowhere([$secret, ($shown[1] ?? ''), ...$codes[1]], $later);
        $this->assertNotNull($this->sessionsOf($person)[0]->authenticator_code_proven_at, 'The first code proves the factor in the session it is set up in.');
    }

    public function test_a_passkey_is_registered_from_the_browsers_answer_and_signs_in_after(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $device = new SoftwareAuthenticator(rtrim((string) config('app.url'), '/'));

        $begun = $this->browse('POST', '/signIn/security/secondFactor/passkey', ['currentPassword' => self::PASSWORD]);
        $page = $this->follow($begun);
        $page->assertStatus(200)->assertSee('/assets/signIn/passkey.js');
        $registered = $this->browse('POST', '/signIn/security/secondFactor/passkey/register', ['name' => 'Laptop', 'answer' => $device->register($this->passkeyOptionsOn($page))]);

        $this->assertSame('/signIn/security/secondFactor/recoveryCodes', $this->pathOf($registered));
        $passkey = (new Passkey)->newQuery()->where('person_id', $person->id)->firstOrFail();
        $this->assertSame('Laptop', $passkey->name);
        $this->assertSame($device->credentialId(), $passkey->credential_id);
        $this->assertSame([['personId' => $person->public_id, 'factor' => 'passkeyOrSecurityKey']], $this->announced(HookName::SecondFactorSetUp));
        $this->browse('POST', '/signIn/signOut');
        $this->signInWithPassword($this->addressOf($person));
        $step = $this->browse('GET', '/signIn/secondFactor');
        $this->assertSame('/signIn/security', $this->pathOf($this->browse('POST', '/signIn/secondFactor/passkey', ['answer' => $device->answer($this->passkeyOptionsOn($step))])));
    }

    public function test_a_passkey_answer_to_options_this_browser_was_not_given_registers_nothing(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $device = new SoftwareAuthenticator(rtrim((string) config('app.url'), '/'));
        $elsewhere = $this->factors->beginPasskey($person);

        $refused = $this->browse('POST', '/signIn/security/secondFactor/passkey/register', ['name' => 'Laptop', 'answer' => $device->register($elsewhere->forBrowser)]);
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($refused), 'No registration waits in this browser.');
        $this->follow($this->browse('POST', '/signIn/security/secondFactor/passkey', ['currentPassword' => self::PASSWORD]));
        $stale = $this->browse('POST', '/signIn/security/secondFactor/passkey/register', ['name' => 'Laptop', 'answer' => $device->register($elsewhere->forBrowser)]);

        $this->assertSame('/signIn/security/secondFactor/passkey', $this->pathOf($stale));
        $this->assertFalse($this->factors->isSetUp($person));
    }

    public function test_a_removal_asks_for_the_second_factor_first_and_is_announced(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithCode($made);
        $authenticator = $this->factors->authenticatorsOf($made['person'])[0];
        $address = '/signIn/security/secondFactor/authenticators/'.$authenticator->public_id.'/remove';

        $sent = $this->browse('POST', $address);
        $this->assertSame('/signIn/secondFactor/change', $this->pathOf($sent));
        $this->assertTrue($this->factors->isSetUp($made['person']));
        $back = $this->browse('POST', '/signIn/secondFactor/change/code', ['code' => $this->nextCode($made['secret'])]);
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($back), 'The browser goes back to the page the change is made on.');
        $removed = $this->browse('POST', $address);

        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($removed));
        $this->assertFalse($this->factors->isSetUp($made['person']));
        $this->assertSame(0, $this->factors->unusedRecoveryCodes($made['person']), 'The last factor takes its recovery codes with it.');
        $this->assertSame([['personId' => $made['person']->public_id, 'factor' => 'authenticatorCode']], $this->announced(HookName::SecondFactorRemoved));
        $this->follow($removed)->assertSee('sign in with one factor');
    }

    public function test_another_persons_factor_is_not_found(): void
    {
        $theirs = $this->withAuthenticator();
        $mine = $this->people->withSignIn();
        $this->givePassword($mine);
        $this->signInWithPassword($this->addressOf($mine));
        $authenticator = $this->factors->authenticatorsOf($theirs['person'])[0];

        $refused = $this->browse('POST', '/signIn/security/secondFactor/authenticators/'.$authenticator->public_id.'/remove', ['currentPassword' => self::PASSWORD]);

        $refused->assertStatus(404);
        $this->assertTrue($this->factors->isSetUp($theirs['person']));
        $this->browse('POST', '/signIn/security/secondFactor/passkeys/'.$authenticator->public_id.'/remove', ['currentPassword' => self::PASSWORD])->assertStatus(404);
    }

    public function test_new_recovery_codes_replace_the_old_set_and_are_shown_once(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithCode($made);
        $this->browse('POST', '/signIn/security/secondFactor/recoveryCodes');
        $this->browse('POST', '/signIn/secondFactor/change/recoveryCode', ['code' => $made['recoveryCodes'][5]]);

        $made2 = $this->browse('POST', '/signIn/security/secondFactor/recoveryCodes');

        $this->assertSame('/signIn/security/secondFactor/recoveryCodes', $this->pathOf($made2));
        $page = (string) $this->follow($made2)->getContent();
        $this->assertSame(10, preg_match_all('#<li><code>([0-9a-z-]{23})</code></li>#', $page, $codes));
        $this->assertSame([], array_intersect($codes[1], $made['recoveryCodes']));
        $this->assertSame(10, $this->factors->unusedRecoveryCodes($made['person']));
        $this->assertStringNotContainsString(($codes[1][0] ?? ''), (string) $this->browse('GET', '/signIn/security/secondFactor/recoveryCodes')->getContent());
        $this->browse('POST', '/signIn/signOut');
        $this->signInWithPassword($this->addressOf($made['person']));
        $this->assertSame('/signIn/secondFactor', $this->pathOf($this->browse('POST', '/signIn/secondFactor/recoveryCode', ['code' => $made['recoveryCodes'][6]])), 'The old set stopped working.');
    }

    public function test_a_browser_that_is_not_signed_in_is_sent_to_sign_in(): void
    {
        foreach (['/signIn/security/secondFactor', '/signIn/security/secondFactor/authenticator', '/signIn/security/secondFactor/passkey', '/signIn/security/secondFactor/recoveryCodes'] as $page) {
            $this->assertSame('/signIn', $this->pathOf($this->browse('GET', $page)), $page);
        }
        $this->assertSame('/signIn', $this->pathOf($this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => self::PASSWORD])));
    }

    /**
     * Sign the person in again in another browser: with no factor confirmed, a password alone does it.
     *
     * @param  Person  $person  The person.
     */
    private function signInStepIsNotAsked(Person $person): void
    {
        $kept = $this->cookie;
        $this->cookie = null;
        $this->assertSame('/signIn/security', $this->pathOf($this->signInWithPassword($this->addressOf($person))));
        $this->cookie = $kept;
    }
}
