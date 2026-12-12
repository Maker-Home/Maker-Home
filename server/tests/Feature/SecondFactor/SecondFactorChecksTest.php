<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactor;

use App\Enums\Catalogue\HookName;
use App\Enums\SecondFactor\SecondFactorType;
use App\Models\SecondFactor\Authenticator;
use App\Models\SecondFactor\Passkey;
use App\Services\SecondFactor\PasskeyCeremonies;
use App\Services\SecondFactor\SecondFactorCheckService;
use App\Support\Refusal;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SecondFactor\SecondFactorSettings;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Tests\Support\SecondFactor\SoftwareAuthenticator;

/**
 * The checks of a second factor that the sign-in pages call (docs/design.md SEC-2, SEC-7, SEC-21, D117,
 * D170): an app's code is accepted once, a recovery code works once, a passkey registered with a
 * software authenticator answers a challenge once and only the challenge this server began for that
 * person as a check, and each success records the factor on the session. How answers are counted is
 * {@see SecondFactorGuessesTest}'s.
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
        $this->assertSame('invalidArgument', $again->code->value);
        $this->assertArrayHasKey('code', $again->fields);
        $this->assertNull($this->stored($other)->authenticator_code_proven_at, 'The code used once proves nothing in another session.');
        $this->assertInstanceOf(Refusal::class, $this->checks->checkCode($other, $this->codes->oathTotp($setUp['secret'], $step - 1)), 'The code the app was set up with is used too.');
        $this->assertNowhere([$setUp['secret'], $code]);
    }

    public function test_an_app_whose_code_is_accepted_records_when_it_was_used_and_the_persons_other_app_and_a_wrong_code_record_nothing(): void
    {
        $first = $this->withAuthenticator();
        $person = $first['person'];
        $secret = $this->factors->newAuthenticator($person)->secret;
        $this->assertNotInstanceOf(Refusal::class, $this->factors->setUpAuthenticator($person, 'Tablet', $secret, $this->codes->getCurrentOtp($secret)));
        [$phone, $tablet] = $this->factors->authenticatorsOf($person);
        $this->assertNull($phone->last_used_at, 'An app just set up has not been used.');
        $this->assertNull($tablet->last_used_at);
        $step = (int) $this->codes->getTimestamp() + 1;

        $this->travel(90)->seconds();
        $this->freezeTime();
        $this->assertInstanceOf(Refusal::class, $this->checks->checkCode($person, $this->wrongCode([$first['secret'], $secret], $step)));
        $this->assertNull($this->usedAt($phone), 'A wrong code records nothing.');
        $this->assertNull($this->usedAt($tablet));
        $signedIn = CarbonImmutable::now();
        $this->assertTrue($this->checks->checkCode($person, $this->codes->oathTotp($first['secret'], $step)));
        $this->assertSame($signedIn->utc()->format('Y-m-d H:i:s.u'), $this->usedAt($phone)?->format('Y-m-d H:i:s.u'), 'The sign-in step records the moment on the app that answered.');
        $this->assertNull($this->usedAt($tablet), 'The person\'s other app is left as it was.');

        $this->travel(60)->seconds();
        $this->freezeTime();
        $reauthenticated = CarbonImmutable::now();
        $this->assertTrue($this->checks->checkCode($this->browserSession($person), $this->codes->oathTotp($secret, $step)));
        $this->assertSame($reauthenticated->utc()->format('Y-m-d H:i:s.u'), $this->usedAt($tablet)?->format('Y-m-d H:i:s.u'), 'A reauthentication answered with a code records it too.');
        $this->assertSame($signedIn->utc()->format('Y-m-d H:i:s.u'), $this->usedAt($phone)?->format('Y-m-d H:i:s.u'));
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
        $this->assertSame(SecondFactorType::PasskeyOrSecurityKey, $setUp->type);
        $passkey = (new Passkey)->newQuery()->where('public_id', $setUp->id->value)->firstOrFail();
        $this->assertSame($device->credentialId(), $passkey->credential_id);
        $this->assertSame($person->id, $passkey->person_id);
        $this->assertSame([['personId' => $person->public_id, 'factor' => 'passkeyOrSecurityKey']], $this->announced(HookName::SecondFactorSetUp));
        $this->assertSame([SecondFactorType::PasskeyOrSecurityKey, SecondFactorType::RecoveryCode], $this->checks->listFactors($person));
        $again = $this->factors->registerPasskey($person, 'Twice', $registration->kept, (new SoftwareAuthenticator($this->origin()))->register($registration->forBrowser));
        $this->assertInstanceOf(Refusal::class, $again, 'Options are good for one answer, even from another key.');

        $challenge = $this->checks->beginPasskeyCheck($person);
        $answer = $device->answer($challenge->forBrowser);
        $session = $this->browserSession($person);
        $other = $this->browserSession($person);

        $this->assertTrue($this->checks->checkPasskey($session, $challenge->kept, $answer));
        $this->assertNotNull($this->stored($session)->passkey_proven_at);
        $this->assertNotNull((new Passkey)->newQuery()->whereKey($passkey->id)->firstOrFail()->last_used_at);
        $replayed = $this->checks->checkPasskey($other, $challenge->kept, $device->answer($challenge->forBrowser));
        $this->assertInstanceOf(Refusal::class, $replayed, 'A challenge answered once cannot be answered again, even with a fresh signature and a counter moved on.');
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
        $challenge = is_string($made->forBrowser['challenge'] ?? null) ? $made->forBrowser['challenge'] : '';
        $forged = Base64UrlSafe::encodeUnpadded(random_bytes(32));
        $notMadeHere = $this->checks->checkPasskey($this->browserSession($person), str_replace($challenge, $forged, $made->kept), $device->answer([...$made->forBrowser, 'challenge' => $forged]));

        foreach ([$fromElsewhere, $asStranger, $notMadeHere] as $refused) {
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertArrayHasKey('passkey', $refused->fields);
        }
    }

    public function test_a_ceremony_is_good_only_for_the_person_and_the_type_it_was_begun_for(): void
    {
        $person = $this->people->withSignIn();
        $other = $this->people->withSignIn();
        $device = new SoftwareAuthenticator($this->origin());
        $theirs = $this->factors->beginPasskey($person);

        $asOther = $this->factors->registerPasskey($other, 'Key', $theirs->kept, (new SoftwareAuthenticator($this->origin()))->register($theirs->forBrowser));
        $this->assertInstanceOf(Refusal::class, $asOther, 'One person\'s registration does not register a key for another.');
        $this->assertSame([], $this->factors->passkeysOf($other));
        $this->assertInstanceOf(FactorSetUp::class, $this->factors->registerPasskey($person, 'Key', $theirs->kept, $device->register($theirs->forBrowser)), 'A ceremony refused for the wrong person stays for its own.');

        $registration = $this->factors->beginPasskey($person);
        $asCheck = $registration->forBrowser;
        $rp = is_array($asCheck['rp'] ?? null) ? $asCheck['rp'] : [];
        $answer = $device->answer(['rpId' => $rp['id'] ?? '', 'challenge' => $asCheck['challenge'] ?? '']);
        $refused = $this->checks->checkPasskey($this->browserSession($person), $registration->kept, $answer);

        $this->assertInstanceOf(Refusal::class, $refused, 'A registration\'s options are not a challenge to sign in with.');
        $this->assertArrayHasKey('passkey', $refused->fields);
    }

    public function test_a_challenge_past_its_time_is_refused(): void
    {
        $person = $this->people->withSignIn();
        $device = new SoftwareAuthenticator($this->origin());
        $registration = $this->factors->beginPasskey($person);
        $this->assertInstanceOf(FactorSetUp::class, $this->factors->registerPasskey($person, 'Key', $registration->kept, $device->register($registration->forBrowser)));
        $challenge = $this->checks->beginPasskeyCheck($person);
        $late = $this->factors->beginPasskey($person);

        $this->travel(61)->seconds();
        $kept = $this->checks->beginPasskeyCheck($person);
        $this->travel(PasskeyCeremonies::PAGE_WAITS_SECONDS - 1)->seconds();
        $this->assertTrue($this->checks->checkPasskey($this->browserSession($person), $kept->kept, $device->answer($kept->forBrowser)), 'A page left open a while still takes its answer.');
        $this->travel(2)->seconds();

        $this->assertInstanceOf(Refusal::class, $this->checks->checkPasskey($this->browserSession($person), $challenge->kept, $device->answer($challenge->forBrowser)));
        $this->assertInstanceOf(Refusal::class, $this->factors->registerPasskey($person, 'Late', $late->kept, (new SoftwareAuthenticator($this->origin()))->register($late->forBrowser)));
    }

    public function test_an_answer_to_a_challenge_gone_or_replaced_is_not_counted_and_one_with_an_unreadable_signature_is_a_wrong_answer(): void
    {
        $this->settings->set(SecondFactorSettings::WRONG_ANSWERS_BEFORE_WAITING, 1);
        $person = $this->people->withSignIn();
        $device = new SoftwareAuthenticator($this->origin());
        $registration = $this->factors->beginPasskey($person);
        $this->assertInstanceOf(FactorSetUp::class, $this->factors->registerPasskey($person, 'Key', $registration->kept, $device->register($registration->forBrowser)));
        $session = $this->browserSession($person);
        $replaced = $this->checks->beginPasskeyCheck($person);
        $drawnAgain = $this->checks->beginPasskeyCheck($person);
        $used = $this->checks->beginPasskeyCheck($person);
        $this->assertTrue($this->checks->checkPasskey($session, $used->kept, $device->answer($used->forBrowser)));

        foreach ([[$drawnAgain->kept, $device->answer($replaced->forBrowser)], [$used->kept, $device->answer($used->forBrowser)]] as [$kept, $answer]) {
            $refused = $this->checks->checkPasskey($session, $kept, $answer);
            $this->assertInstanceOf(Refusal::class, $refused);
            $this->assertSame(SecondFactorCheckService::DRAW_AGAIN, $refused->fields['passkey'] ?? null);
        }
        $this->assertSame(0, DB::table('security_events')->where('subject', 'like', '%'.$session->public_id)->count(), 'Neither was counted: the free answer is still free.');

        $forged = $this->checks->beginPasskeyCheck($person);
        $credential = json_decode($device->answer($forged->forBrowser), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($credential);
        $this->assertIsArray($credential['response']);
        $credential['response']['signature'] = rtrim(strtr(base64_encode(random_bytes(40)), '+/', '-_'), '=');
        $wrong = $this->checks->checkPasskey($session, $forged->kept, json_encode($credential, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
        $this->assertInstanceOf(Refusal::class, $wrong);
        $this->assertSame('invalidArgument', $wrong->code->value, 'A signature that is not one is a wrong answer, not a failure.');
        $again = $this->checks->beginPasskeyCheck($person);
        $credential = json_decode($device->answer($again->forBrowser), true, 512, JSON_THROW_ON_ERROR);
        $this->assertIsArray($credential);
        $this->assertIsArray($credential['response']);
        $credential['response']['signature'] = 'AAAA';
        $this->assertSame('invalidArgument', $this->refusalOf($this->checks->checkPasskey($session, $again->kept, json_encode($credential, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES)))->code->value);
        $next = $this->checks->beginPasskeyCheck($person);
        $this->assertSame('overLimit', $this->refusalOf($this->checks->checkPasskey($session, $next->kept, $device->answer($next->forBrowser)))->code->value, 'The wrong one took a place in the count.');
    }

    public function test_a_key_that_does_not_verify_the_person_is_taken_and_one_whose_counter_did_not_move_is_refused(): void
    {
        $person = $this->people->withSignIn();
        $device = new SoftwareAuthenticator($this->origin());
        $device->verifiesPerson = false;
        $registration = $this->factors->beginPasskey($person);
        $selection = is_array($registration->forBrowser['authenticatorSelection'] ?? null) ? $registration->forBrowser['authenticatorSelection'] : [];

        $this->assertSame('discouraged', $selection['residentKey'] ?? null);
        $this->assertSame('preferred', $selection['userVerification'] ?? null);
        $this->assertInstanceOf(FactorSetUp::class, $this->factors->registerPasskey($person, 'Plain key', $registration->kept, $device->register($registration->forBrowser)), 'A plain security key with no PIN is registered.');
        $challenge = $this->checks->beginPasskeyCheck($person);
        $this->assertSame('preferred', $challenge->forBrowser['userVerification'] ?? null);
        $this->assertTrue($this->checks->checkPasskey($this->browserSession($person), $challenge->kept, $device->answer($challenge->forBrowser)), 'Having the key after the password is the second factor.');

        $device->raisesCounter = false;
        $copied = $this->checks->beginPasskeyCheck($person);
        $this->assertInstanceOf(Refusal::class, $this->checks->checkPasskey($this->browserSession($person), $copied->kept, $device->answer($copied->forBrowser)), 'A counter that did not move is a copied key.');
    }

    public function test_a_person_with_no_factor_has_no_way_to_prove_and_no_code_proves_anything(): void
    {
        $person = $this->people->withSignIn();
        $session = $this->browserSession($person);

        $this->assertSame([], $this->checks->listFactors($person));
        $this->assertInstanceOf(Refusal::class, $this->checks->checkCode($session, '123456'));
        $this->assertInstanceOf(Refusal::class, $this->checks->checkRecoveryCode($session, 'aaaaa-aaaaa-aaaaa-aaaaa'));
        $this->assertNull($this->stored($session)->authenticator_code_proven_at);
    }

    /**
     * When an app was last used, read again from the database.
     *
     * @param  Authenticator  $app  The app as the test holds it.
     */
    private function usedAt(Authenticator $app): ?CarbonImmutable
    {
        return (new Authenticator)->newQuery()->whereKey($app->id)->firstOrFail()->last_used_at;
    }

    /**
     * A six-digit code that none of the secrets gives at or around the step.
     *
     * @param  list<string>  $secrets  The person's apps' secrets.
     * @param  int  $step  The time step the test's codes are drawn for.
     */
    private function wrongCode(array $secrets, int $step): string
    {
        $right = [];
        foreach ($secrets as $secret) {
            foreach (range($step - 3, $step + 3) as $near) {
                $right[] = $this->codes->oathTotp($secret, $near);
            }
        }
        $code = 0;
        while (in_array(sprintf('%06d', $code), $right, true)) {
            $code++;
        }

        return sprintf('%06d', $code);
    }

    /**
     * The refusal a check gave.
     *
     * @param  true|Refusal  $answer  What the check answered.
     */
    private function refusalOf(true|Refusal $answer): Refusal
    {
        $this->assertInstanceOf(Refusal::class, $answer);

        return $answer;
    }

    /**
     * The origin a browser on the server's own pages reports.
     */
    private function origin(): string
    {
        return rtrim((string) config('app.url'), '/');
    }
}
