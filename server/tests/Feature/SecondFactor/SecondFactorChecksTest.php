<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactor;

use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\SecondFactor\SecondFactorKind;
use App\Models\SecondFactor\Passkey;
use App\Support\RateLimits\RateLimitSettings;
use App\Support\Refusal;
use App\Support\SecondFactor\FactorSetUp;
use Illuminate\Support\Facades\DB;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * The checks of a second factor that the sign-in pages call (docs/design.md SEC-2, SEC-7, SEC-21, D117,
 * D170): an app's code is accepted once, a recovery code works once, a passkey registered with a
 * software authenticator answers a challenge once, each success records the factor on the session, and a
 * wrong answer is counted against the person until every answer for them is refused.
 */
final class SecondFactorChecksTest extends SecondFactorTestCase
{
    public function test_an_apps_code_is_accepted_once_and_the_same_code_is_refused_the_second_time(): void
    {
        $setUp = $this->withAuthenticator();
        $step = (int) $this->codes->getTimestamp() + 1;
        $code = $this->codes->oathTotp($setUp['secret'], $step);
        $session = $this->browserSession($setUp['person']);
        $other = $this->browserSession($setUp['person']);

        $this->assertTrue($this->checks->checkCode($session, $code));
        $again = $this->checks->checkCode($other, $code);

        $this->assertNotNull($this->stored($session)->authenticator_code_proven_at);
        $this->assertInstanceOf(Refusal::class, $again);
        $this->assertSame('malformed', $again->code->value);
        $this->assertArrayHasKey('code', $again->fields);
        $this->assertNull($this->stored($other)->authenticator_code_proven_at, 'The code used once proves nothing in another session.');
        $this->assertInstanceOf(Refusal::class, $this->checks->checkCode($other, $this->codes->oathTotp($setUp['secret'], $step - 1)), 'The code the app was set up with is used too.');
        $this->assertNowhere([$setUp['secret'], $code]);
    }

    public function test_a_wrong_code_proves_nothing_and_past_the_limit_every_answer_for_the_person_is_refused(): void
    {
        $this->settings->set(RateLimitSettings::perTarget(RateLimitClass::SignIn), 2);
        $setUp = $this->withAuthenticator();
        $session = $this->browserSession($setUp['person']);
        $elsewhere = $this->browserSession($setUp['person']);

        $first = $this->checks->checkCode($session, 'abcdef');
        $second = $this->checks->checkRecoveryCode($session, 'not-a-code');
        $right = $this->codes->oathTotp($setUp['secret'], (int) $this->codes->getTimestamp() + 1);
        $over = $this->checks->checkCode($elsewhere, $right);

        $this->assertInstanceOf(Refusal::class, $first);
        $this->assertInstanceOf(Refusal::class, $second);
        $this->assertInstanceOf(Refusal::class, $over);
        $this->assertSame('overLimit', $over->code->value, 'Counted by the person, from any session.');
        $this->assertNull($this->stored($elsewhere)->authenticator_code_proven_at);
        $this->assertSame(1, DB::table('security_events')->where('counted_by', 'target')->where('subject', 'secondFactor:'.$setUp['person']->public_id)->count());
        $this->travel(61)->seconds();
        $this->assertTrue($this->checks->checkCode($elsewhere, $right), 'The person is slowed, never locked out.');
    }

    public function test_a_recovery_code_works_once_however_it_is_typed(): void
    {
        $setUp = $this->withAuthenticator();
        $code = $setUp['recoveryCodes'][3];
        $session = $this->browserSession($setUp['person']);
        $other = $this->browserSession($setUp['person']);

        $this->assertTrue($this->checks->checkRecoveryCode($session, ' '.strtoupper(str_replace('-', ' ', $code)).' '));
        $again = $this->checks->checkRecoveryCode($other, $code);

        $this->assertNotNull($this->stored($session)->authenticator_code_proven_at);
        $this->assertInstanceOf(Refusal::class, $again);
        $this->assertArrayHasKey('recoveryCode', $again->fields);
        $this->assertNull($this->stored($other)->authenticator_code_proven_at);
        $this->assertSame(9, $this->factors->unusedRecoveryCodes($setUp['person']));
        $this->assertNowhere($setUp['recoveryCodes']);
    }

    public function test_a_passkey_is_registered_with_a_software_authenticator_and_then_answers_a_challenge_once(): void
    {
        $person = $this->people->withSignIn();
        $device = new SoftwareAuthenticator(rtrim((string) config('app.url'), '/'));
        $registration = $this->factors->beginPasskey($person);

        $setUp = $this->factors->registerPasskey($person, 'Security key', $registration->kept, $device->register($registration->forBrowser));

        $this->assertInstanceOf(FactorSetUp::class, $setUp);
        $this->assertSame(SecondFactorKind::PasskeyOrSecurityKey, $setUp->kind);
        $passkey = (new Passkey)->newQuery()->where('public_id', $setUp->id->value)->firstOrFail();
        $this->assertSame($device->credentialId(), $passkey->credential_id);
        $this->assertSame($person->id, $passkey->person_id);
        $this->assertSame([['personId' => $person->public_id, 'factor' => 'passkeyOrSecurityKey']], $this->announced(HookName::SecondFactorSetUp));
        $this->assertSame([SecondFactorKind::PasskeyOrSecurityKey, SecondFactorKind::RecoveryCode], $this->checks->waysFor($person));
        $again = $this->factors->registerPasskey($person, 'Twice', $registration->kept, $device->register($registration->forBrowser));
        $this->assertInstanceOf(Refusal::class, $again, 'Options are good for one answer.');

        $challenge = $this->checks->beginPasskeyCheck($person);
        $answer = $device->answer($challenge->forBrowser);
        $session = $this->browserSession($person);
        $other = $this->browserSession($person);

        $this->assertTrue($this->checks->checkPasskey($session, $challenge->kept, $answer));
        $this->assertNotNull($this->stored($session)->passkey_proven_at);
        $this->assertNotNull((new Passkey)->newQuery()->whereKey($passkey->id)->firstOrFail()->last_used_at);
        $replayed = $this->checks->checkPasskey($other, $challenge->kept, $answer);
        $this->assertInstanceOf(Refusal::class, $replayed, 'A challenge answered once cannot be answered again.');
        $this->assertNull($this->stored($other)->passkey_proven_at);
        $next = $this->checks->beginPasskeyCheck($person);
        $this->assertTrue($this->checks->checkPasskey($other, $next->kept, $device->answer($next->forBrowser)));
    }

    public function test_a_passkey_answer_is_refused_from_another_origin_for_another_person_and_for_a_challenge_not_made_here(): void
    {
        $person = $this->people->withSignIn();
        $stranger = $this->people->withSignIn();
        $device = new SoftwareAuthenticator(rtrim((string) config('app.url'), '/'));
        $registration = $this->factors->beginPasskey($person);
        $this->assertInstanceOf(FactorSetUp::class, $this->factors->registerPasskey($person, 'Phone', $registration->kept, $device->register($registration->forBrowser)));
        $strangerSecret = $this->factors->newAuthenticator($stranger)->secret;
        $this->assertInstanceOf(FactorSetUp::class, $this->factors->setUpAuthenticator($stranger, 'Phone', $strangerSecret, $this->codes->getCurrentOtp($strangerSecret)));

        $foreign = $this->checks->beginPasskeyCheck($person);
        $fromElsewhere = $this->checks->checkPasskey($this->browserSession($person), $foreign->kept, $device->answer($foreign->forBrowser, 'https://elsewhere.example.org'));
        $forStranger = $this->checks->beginPasskeyCheck($stranger);
        $asStranger = $this->checks->checkPasskey($this->browserSession($stranger), $forStranger->kept, $device->answer($forStranger->forBrowser));
        $made = $this->checks->beginPasskeyCheck($person);
        $notMadeHere = $this->checks->checkPasskey($this->browserSession($person), str_replace('"challenge":"', '"challenge":"AA', $made->kept), $device->answer($made->forBrowser));

        foreach ([$fromElsewhere, $asStranger, $notMadeHere] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertArrayHasKey('passkey', $refused->fields);
        }
    }

    public function test_a_person_with_no_factor_has_no_way_to_prove_and_no_code_proves_anything(): void
    {
        $person = $this->people->withSignIn();
        $session = $this->browserSession($person);

        $this->assertSame([], $this->checks->waysFor($person));
        $this->assertInstanceOf(Refusal::class, $this->checks->checkCode($session, '123456'));
        $this->assertInstanceOf(Refusal::class, $this->checks->checkRecoveryCode($session, 'aaaaa-aaaaa-aaaaa-aaaaa'));
        $this->assertNull($this->stored($session)->authenticator_code_proven_at);
    }
}
