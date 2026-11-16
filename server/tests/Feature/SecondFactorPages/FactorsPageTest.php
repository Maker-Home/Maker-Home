<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Enums\Catalogue\HookName;
use App\Models\People\Person;
use App\Models\SecondFactor\Passkey;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Refusal;
use App\Support\SecondFactor\SecondFactorSettings;
use App\Support\SecondFactorPages\SecondPress;
use App\Support\SecondFactorPages\WaitingSetUp;
use App\Support\SignInPages\SignInPagesSettings;
use Illuminate\Support\Facades\DB;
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
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($this->browse('GET', '/signIn/security/secondFactor/authenticator')), 'Nothing waits without the reauthentication.');
        $begun = $this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => self::PASSWORD]);
        $this->assertSame('/signIn/security/secondFactor/authenticator', $this->pathOf($begun));
        $page = $this->follow($begun);
        $page->assertStatus(200);
        $html = (string) $page->getContent();
        $this->assertSame(1, preg_match('#<code data-testid="secret">([A-Z2-7 ]+)</code>#', $html, $shown));
        $secret = str_replace(' ', '', ($shown[1] ?? ''));
        $this->assertSame(1, preg_match('#<svg [^>]*role="img"[^>]*><rect [^>]*fill="white"/><path fill="black" d="M[0-9 hvMz-]+"/></svg>#', $html), 'The QR code is drawn inline.');
        $this->assertStringNotContainsString('style=', $html);
        $this->assertStringNotContainsString('<script', $html);
        $this->assertFalse($this->factors->isSetUp($person), 'Nothing counts before the first code.');
        $this->signInStepIsNotAsked($person);

        $setUp = $this->setUpIdOn($page);
        $wrong = $this->browse('POST', '/signIn/security/secondFactor/authenticator/confirm', ['setUp' => $setUp, 'name' => 'Phone', 'code' => $this->wrongCode($secret)]);
        $this->assertSame('/signIn/security/secondFactor/authenticator', $this->pathOf($wrong));
        $this->assertFalse($this->factors->isSetUp($person));
        $again = (string) $this->follow($wrong)->getContent();
        $this->assertStringNotContainsString(($shown[1] ?? ''), $again, 'The secret is drawn once, and not again after a wrong code.');
        $this->assertStringNotContainsString('<svg', $again);
        $this->assertStringContainsString('The key was shown once', $again);
        $this->assertSame($setUp, $this->setUpIdOn($this->follow($wrong)), 'The form for the code alone is still drawn for the same set-up.');
        $confirmed = $this->browse('POST', '/signIn/security/secondFactor/authenticator/confirm', ['setUp' => $setUp, 'name' => 'Phone', 'code' => $this->codes->getCurrentOtp($secret)]);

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

    public function test_a_password_held_after_too_many_wrong_ones_is_told_to_wait_and_sets_nothing_up(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $this->settings->set(SignInPagesSettings::WRONG_PASSWORDS_BEFORE_SLOWING, 1);
        $this->freezeTime();
        $this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => 'not the password at all']);
        $this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => 'nor is this one']);

        $held = $this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => self::PASSWORD]);

        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($held));
        $this->follow($held)->assertSee('too many wrong passwords for this address. Wait 2 seconds')->assertDontSee('That is not your password.');
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($this->browse('GET', '/signIn/security/secondFactor/authenticator')), 'Nothing waits to be set up.');
    }

    public function test_a_passkey_is_registered_from_the_browsers_answer_and_signs_in_after(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $device = new SoftwareAuthenticator(rtrim((string) config('app.url'), '/'));

        $begun = $this->browse('POST', '/signIn/security/secondFactor/passkey', ['currentPassword' => self::PASSWORD]);
        $page = $this->follow($begun);
        $page->assertStatus(200)->assertSee('/assets/signIn/passkey.js?v=')->assertSee('A passkey or security key needs scripts switched on in this browser.');
        $registered = $this->browse('POST', '/signIn/security/secondFactor/passkey/register', ['setUp' => $this->setUpIdOn($page), 'name' => 'Laptop', 'answer' => $device->register($this->passkeyOptionsOn($page))]);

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

        $refused = $this->browse('POST', '/signIn/security/secondFactor/passkey/register', ['setUp' => str_repeat('0', 32), 'name' => 'Laptop', 'answer' => $device->register($elsewhere->forBrowser)]);
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($refused), 'No registration waits in this browser.');
        $page = $this->follow($this->browse('POST', '/signIn/security/secondFactor/passkey', ['currentPassword' => self::PASSWORD]));
        $stale = $this->browse('POST', '/signIn/security/secondFactor/passkey/register', ['setUp' => $this->setUpIdOn($page), 'name' => 'Laptop', 'answer' => $device->register($elsewhere->forBrowser)]);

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

    public function test_a_removal_posted_twice_answers_the_second_press_as_the_first_and_any_other_id_is_still_not_found(): void
    {
        $made = $this->withAuthenticator();
        $theirs = $this->withAuthenticator();
        $this->signInWithCode($made);
        $address = '/signIn/security/secondFactor/authenticators/'.$this->factors->authenticatorsOf($made['person'])[0]->public_id.'/remove';
        $this->browse('POST', $address);
        $this->browse('POST', '/signIn/secondFactor/change/code', ['code' => $this->nextCode($made['secret'])]);

        $first = $this->browse('POST', $address);
        $second = $this->browse('POST', $address);

        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($first));
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($second), 'The second press goes where the first did.');
        $this->follow($second)->assertStatus(200)->assertSee('sign in with one factor');
        $this->assertCount(1, $this->announced(HookName::SecondFactorRemoved), 'It was removed once.');
        $this->browse('POST', '/signIn/security/secondFactor/authenticators/'.$this->factors->authenticatorsOf($theirs['person'])[0]->public_id.'/remove', ['currentPassword' => self::PASSWORD])->assertStatus(404);
        $this->browse('POST', '/signIn/security/secondFactor/passkeys/'.$this->factors->authenticatorsOf($theirs['person'])[0]->public_id.'/remove', ['currentPassword' => self::PASSWORD])->assertStatus(404);
        $this->travel(SecondPress::SECONDS + 1)->seconds();
        $this->browse('POST', $address, ['currentPassword' => self::PASSWORD])->assertStatus(404);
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
    }

    public function test_a_passkey_is_removed_by_its_owner_through_the_step_and_another_persons_by_its_real_id_is_not_found(): void
    {
        $theirs = $this->withPasskey();
        $mine = $this->withPasskey();
        $this->signInWithPassword($this->addressOf($mine['person']));
        $step = $this->browse('GET', '/signIn/secondFactor');
        $this->browse('POST', '/signIn/secondFactor/passkey', ['answer' => $mine['device']->answer($this->passkeyOptionsOn($step))]);
        $theirKey = $this->factors->passkeysOf($theirs['person'])[0];

        $this->browse('POST', '/signIn/security/secondFactor/passkeys/'.$theirKey->public_id.'/remove', ['currentPassword' => self::PASSWORD])->assertStatus(404);

        $this->assertCount(1, $this->factors->passkeysOf($theirs['person']), 'Another person\'s passkey is still on record.');
        $mineKey = $this->factors->passkeysOf($mine['person'])[0];
        $address = '/signIn/security/secondFactor/passkeys/'.$mineKey->public_id.'/remove';
        $this->assertSame('/signIn/secondFactor/change', $this->pathOf($this->browse('POST', $address)));
        $this->browse('GET', '/signIn/secondFactor/change')->assertSee('Remove the passkey or security key you chose');
        $page = $this->browse('GET', '/signIn/secondFactor/change');
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($this->browse('POST', '/signIn/secondFactor/change/passkey', ['answer' => $mine['device']->answer($this->passkeyOptionsOn($page))])), 'A passkey answers the change step too.');
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($this->browse('POST', $address)));
        $this->assertSame([], $this->factors->passkeysOf($mine['person']));
        $this->assertSame(0, $this->factors->unusedRecoveryCodes($mine['person']), 'The last factor takes its recovery codes with it.');
        $this->assertSame([['personId' => $mine['person']->public_id, 'factor' => 'passkeyOrSecurityKey']], $this->announced(HookName::SecondFactorRemoved));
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

    public function test_a_set_up_replaced_by_a_newer_one_in_another_tab_is_sent_to_the_newer_and_its_code_is_not_counted(): void
    {
        $this->settings->set(SecondFactorSettings::WRONG_ANSWERS_BEFORE_WAITING, 1);
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $first = $this->follow($this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => self::PASSWORD]));
        $this->assertSame(1, preg_match('#<code data-testid="secret">([A-Z2-7 ]+)</code>#', (string) $first->getContent(), $shown));
        $oldSecret = str_replace(' ', '', ($shown[1] ?? ''));
        $this->follow($this->browse('POST', '/signIn/security/secondFactor/passkey', ['currentPassword' => self::PASSWORD]));

        foreach ([1, 2] as $press) {
            $sent = $this->browse('POST', '/signIn/security/secondFactor/authenticator/confirm', ['setUp' => $this->setUpIdOn($first), 'name' => 'Phone', 'code' => $this->codes->getCurrentOtp($oldSecret)]);
            $this->assertSame('/signIn/security/secondFactor/passkey', $this->pathOf($sent), 'Sent to the set-up that waits now.');
            $this->follow($sent)->assertSee(WaitingSetUp::REPLACED);
        }

        $this->assertFalse($this->factors->isSetUp($person));
        $this->assertSame(0, DB::table('security_events')->where('subject', 'secondFactor:'.$person->public_id)->count(), 'Nothing was counted, so no wait began.');
    }

    public function test_a_passkey_form_drawn_for_a_set_up_a_newer_one_replaced_is_sent_to_the_newer_and_registers_nothing(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $device = new SoftwareAuthenticator(rtrim((string) config('app.url'), '/'));
        $old = $this->follow($this->browse('POST', '/signIn/security/secondFactor/passkey', ['currentPassword' => self::PASSWORD]));
        $answer = $device->register($this->passkeyOptionsOn($old));
        $newer = $this->follow($this->browse('POST', '/signIn/security/secondFactor/passkey', ['currentPassword' => self::PASSWORD]));

        $sent = $this->browse('POST', '/signIn/security/secondFactor/passkey/register', ['setUp' => $this->setUpIdOn($old), 'name' => 'Laptop', 'answer' => $answer]);

        $this->assertNotSame($this->setUpIdOn($old), $this->setUpIdOn($newer));
        $this->assertSame('/signIn/security/secondFactor/passkey', $this->pathOf($sent), 'Sent to the set-up that waits now.');
        $this->follow($sent)->assertSee(WaitingSetUp::REPLACED);
        $this->assertSame([], $this->factors->passkeysOf($person), 'The old form\'s answer was not checked.');
    }

    public function test_new_recovery_codes_for_a_person_with_no_second_factor_are_refused_in_the_services_words_before_any_password_is_judged(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));

        $refused = $this->browse('POST', '/signIn/security/secondFactor/recoveryCodes', ['currentPassword' => 'not the password at all']);

        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($refused));
        $this->follow($refused)->assertSee(SecondFactorService::NO_FACTOR_FOR_CODES)->assertDontSee('That is not your password.');
        $this->assertSame(0, $this->factors->unusedRecoveryCodes($person));
        $this->assertInstanceOf(Refusal::class, $this->factors->ownRecoveryCodes($person), 'The service gives none either.');
    }

    public function test_a_confirm_pressed_twice_lands_both_presses_on_the_recovery_codes_and_shows_them(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $page = $this->follow($this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => self::PASSWORD]));
        $this->assertSame(1, preg_match('#<code data-testid="secret">([A-Z2-7 ]+)</code>#', (string) $page->getContent(), $shown));
        $confirm = ['setUp' => $this->setUpIdOn($page), 'name' => 'Phone', 'code' => $this->codes->getCurrentOtp(str_replace(' ', '', ($shown[1] ?? '')))];

        $first = $this->browse('POST', '/signIn/security/secondFactor/authenticator/confirm', $confirm);
        $second = $this->browse('POST', '/signIn/security/secondFactor/authenticator/confirm', $confirm);

        $this->assertSame('/signIn/security/secondFactor/recoveryCodes', $this->pathOf($first));
        $this->assertSame('/signIn/security/secondFactor/recoveryCodes', $this->pathOf($second), 'The second press goes where the first did.');
        $this->assertSame(10, preg_match_all('#<li><code>([0-9a-z-]{23})</code></li>#', (string) $this->follow($second)->getContent()), 'The codes are shown, once.');
        $this->assertCount(1, $this->factors->authenticatorsOf($person));
    }

    public function test_a_passkey_registration_pressed_twice_lands_both_presses_on_the_recovery_codes(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $device = new SoftwareAuthenticator(rtrim((string) config('app.url'), '/'));
        $page = $this->follow($this->browse('POST', '/signIn/security/secondFactor/passkey', ['currentPassword' => self::PASSWORD]));
        $register = ['setUp' => $this->setUpIdOn($page), 'name' => 'Laptop', 'answer' => $device->register($this->passkeyOptionsOn($page))];

        $first = $this->browse('POST', '/signIn/security/secondFactor/passkey/register', $register);
        $second = $this->browse('POST', '/signIn/security/secondFactor/passkey/register', $register);

        $this->assertSame('/signIn/security/secondFactor/recoveryCodes', $this->pathOf($first));
        $this->assertSame('/signIn/security/secondFactor/recoveryCodes', $this->pathOf($second));
        $this->assertSame(10, preg_match_all('#<li><code>([0-9a-z-]{23})</code></li>#', (string) $this->follow($second)->getContent()));
        $this->assertCount(1, $this->factors->passkeysOf($person));
    }

    public function test_a_set_up_begun_on_a_password_alone_is_not_confirmed_once_the_person_has_a_second_factor(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $app = $this->follow($this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => self::PASSWORD]));
        $this->assertSame(1, preg_match('#<code data-testid="secret">([A-Z2-7 ]+)</code>#', (string) $app->getContent(), $shown));
        $appBrowser = $this->cookie;
        $this->cookie = null;
        $this->signInWithPassword($this->addressOf($person));
        $key = $this->follow($this->browse('POST', '/signIn/security/secondFactor/passkey', ['currentPassword' => self::PASSWORD]));
        $keyBrowser = $this->cookie;
        $this->cookie = $appBrowser;
        $this->assertSame('/signIn/security/secondFactor/recoveryCodes', $this->pathOf($this->browse('POST', '/signIn/security/secondFactor/authenticator/confirm', ['setUp' => $this->setUpIdOn($app), 'name' => 'Phone', 'code' => $this->codes->getCurrentOtp(str_replace(' ', '', ($shown[1] ?? '')))])), 'One browser sets a factor up.');
        $codes = $this->factors->unusedRecoveryCodes($person);
        $this->cookie = $keyBrowser;
        $device = new SoftwareAuthenticator(rtrim((string) config('app.url'), '/'));

        $late = $this->browse('POST', '/signIn/security/secondFactor/passkey/register', ['setUp' => $this->setUpIdOn($key), 'name' => 'Laptop', 'answer' => $device->register($this->passkeyOptionsOn($key))]);

        $this->assertSame('/signIn/secondFactor/change', $this->pathOf($late), 'The browser that began on the password gives the second factor first.');
        $this->assertSame([], $this->factors->passkeysOf($person), 'Nothing was registered.');
        $this->assertSame($codes, $this->factors->unusedRecoveryCodes($person), 'The recovery codes were not replaced.');
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($this->browse('GET', '/signIn/security/secondFactor/passkey')), 'The set-up is forgotten.');
    }

    public function test_an_app_set_up_begun_on_a_password_alone_is_not_confirmed_once_the_person_has_a_second_factor(): void
    {
        $person = $this->people->withSignIn();
        $this->givePassword($person);
        $this->signInWithPassword($this->addressOf($person));
        $app = $this->follow($this->browse('POST', '/signIn/security/secondFactor/authenticator', ['currentPassword' => self::PASSWORD]));
        $this->assertSame(1, preg_match('#<code data-testid="secret">([A-Z2-7 ]+)</code>#', (string) $app->getContent(), $shown));
        $appBrowser = $this->cookie;
        $this->cookie = null;
        $this->signInWithPassword($this->addressOf($person));
        $key = $this->follow($this->browse('POST', '/signIn/security/secondFactor/passkey', ['currentPassword' => self::PASSWORD]));
        $device = new SoftwareAuthenticator(rtrim((string) config('app.url'), '/'));
        $this->assertSame('/signIn/security/secondFactor/recoveryCodes', $this->pathOf($this->browse('POST', '/signIn/security/secondFactor/passkey/register', ['setUp' => $this->setUpIdOn($key), 'name' => 'Laptop', 'answer' => $device->register($this->passkeyOptionsOn($key))])), 'One browser sets a factor up.');
        $this->cookie = $appBrowser;

        $late = $this->browse('POST', '/signIn/security/secondFactor/authenticator/confirm', ['setUp' => $this->setUpIdOn($app), 'name' => 'Phone', 'code' => $this->codes->getCurrentOtp(str_replace(' ', '', ($shown[1] ?? '')))]);

        $this->assertSame('/signIn/secondFactor/change', $this->pathOf($late));
        $this->assertSame([], $this->factors->authenticatorsOf($person), 'Nothing was set up.');
        $this->assertSame('/signIn/security/secondFactor', $this->pathOf($this->browse('GET', '/signIn/security/secondFactor/authenticator')), 'The set-up is forgotten.');
    }

    public function test_new_recovery_codes_not_yet_shown_are_never_shown_to_the_next_person_signed_in_on_that_browser(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithCode($made);
        $this->browse('POST', '/signIn/security/secondFactor/recoveryCodes');
        $this->browse('POST', '/signIn/secondFactor/change/recoveryCode', ['code' => $made['recoveryCodes'][0]]);
        $this->assertSame('/signIn/security/secondFactor/recoveryCodes', $this->pathOf($this->browse('POST', '/signIn/security/secondFactor/recoveryCodes')), 'Made, and not yet shown.');
        $next = $this->people->withSignIn();
        $this->givePassword($next);

        $this->signInWithPassword($this->addressOf($next));
        $page = (string) $this->browse('GET', '/signIn/security/secondFactor/recoveryCodes')->getContent();

        $this->assertSame(0, preg_match_all('#<li><code>([0-9a-z-]{23})</code></li>#', $page));
        $this->assertStringContainsString('Recovery codes are shown once', $page);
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
