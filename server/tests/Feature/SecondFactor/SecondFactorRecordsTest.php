<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactor;

use App\Enums\Catalogue\HookName;
use App\Enums\SecondFactor\SecondFactorType;
use App\Models\SecondFactor\Authenticator;
use App\Models\SecondFactor\RecoveryCode;
use App\Services\SecondFactor\SecondFactorService;
use App\Support\Refusal;
use App\Support\SecondFactor\FactorSetUp;
use App\Support\SecondFactor\SecondFactorKeys;
use App\Support\Secrets\Keyring;
use Illuminate\Support\Facades\DB;

/**
 * A person's second factors as records (docs/design.md SEC-2, SEC-64, AUD-1, D117): an authenticator app
 * is stored only once a code from it is typed, its secret encrypted through the keyring; recovery codes
 * come with it, kept as fingerprints; setting one up and removing one are audited and announced inside
 * the change's transaction, and no secret or code is in any entry, row or log line.
 */
final class SecondFactorRecordsTest extends SecondFactorTestCase
{
    public function test_an_app_is_stored_only_after_a_right_code_and_its_secret_only_encrypted(): void
    {
        $person = $this->people->withSignIn();
        $new = $this->factors->newAuthenticator($person);
        $this->assertMatchesRegularExpression('/^[A-Z2-7]{32}$/', $new->secret);
        $this->assertStringStartsWith('otpauth://totp/', $new->setUpAddress);

        $wrong = $this->factors->setUpAuthenticator($person, 'Phone', $new->secret, $this->wrongCode($new->secret));
        $this->assertInstanceOf(Refusal::class, $wrong);
        $this->assertArrayHasKey('code', $wrong->fields);
        $this->assertFalse($this->factors->isSetUp($person));
        $this->assertSame([], $this->announced(HookName::SecondFactorSetUp));

        $setUp = $this->factors->setUpAuthenticator($person, 'Phone', $new->secret, $this->codes->getCurrentOtp($new->secret));

        $this->assertInstanceOf(FactorSetUp::class, $setUp);
        $this->assertSame(SecondFactorType::AuthenticatorCode, $setUp->type);
        $this->assertTrue($this->factors->isSetUp($person));
        $stored = (new Authenticator)->newQuery()->where('public_id', $setUp->id->value)->firstOrFail();
        $this->assertStringNotContainsString($new->secret, $stored->encrypted_secret);
        $this->assertSame($new->secret, $this->app->make(Keyring::class)->decrypt(SecondFactorKeys::authenticatorSecrets(), $stored->encrypted_secret));
        $this->assertSame([['personId' => $person->public_id, 'factor' => 'authenticatorCode']], $this->announced(HookName::SecondFactorSetUp));
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $setUp->id->value)->where('action', 'created')->count());
        $this->assertNowhere([$new->secret, ...$setUp->recoveryCodes]);
    }

    public function test_recovery_codes_are_kept_as_fingerprints_and_a_new_factor_replaces_the_set(): void
    {
        $first = $this->withAuthenticator();
        $person = $first['person'];

        $this->assertCount(SecondFactorService::RECOVERY_CODE_COUNT, array_unique($first['recoveryCodes']));
        $this->assertMatchesRegularExpression('/^([2-9a-hjkmnp-z]{5}-){3}[2-9a-hjkmnp-z]{5}$/', $first['recoveryCodes'][0]);
        $fingerprints = (new RecoveryCode)->newQuery()->where('person_id', $person->id)->orderBy('id')->pluck('fingerprint')->all();
        $this->assertSame(array_map(static fn (string $code): string => hash('sha256', str_replace('-', '', $code)), $first['recoveryCodes']), $fingerprints);
        $this->assertSame(SecondFactorService::RECOVERY_CODE_COUNT, $this->factors->unusedRecoveryCodes($person));

        $again = $this->factors->newRecoveryCodes($person);

        $this->assertSame([], array_intersect($again, $first['recoveryCodes']));
        $this->assertSame(SecondFactorService::RECOVERY_CODE_COUNT, $this->factors->unusedRecoveryCodes($person));
        $this->assertNowhere([...$first['recoveryCodes'], ...$again]);
    }

    public function test_removing_the_last_factor_takes_its_recovery_codes_with_it_and_announces(): void
    {
        $setUp = $this->withAuthenticator();
        $person = $setUp['person'];
        $secret = $this->factors->newAuthenticator($person)->secret;
        $second = $this->factors->setUpAuthenticator($person, 'Tablet', $secret, $this->codes->getCurrentOtp($secret));
        $this->assertInstanceOf(FactorSetUp::class, $second);
        [$older, $newer] = $this->factors->authenticatorsOf($person);

        $this->factors->removeAuthenticator($older);

        $this->assertTrue($this->factors->isSetUp($person));
        $this->assertSame(SecondFactorService::RECOVERY_CODE_COUNT, $this->factors->unusedRecoveryCodes($person));

        $this->factors->removeAuthenticator($newer);

        $this->assertFalse($this->factors->isSetUp($person));
        $this->assertSame(0, (new RecoveryCode)->newQuery()->where('person_id', $person->id)->count());
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $newer->public_id)->where('action', 'deleted')->count());
        $this->assertSame([
            ['personId' => $person->public_id, 'factor' => 'authenticatorCode'],
            ['personId' => $person->public_id, 'factor' => 'authenticatorCode'],
        ], $this->announced(HookName::SecondFactorRemoved));
    }

    public function test_an_app_is_found_only_under_its_own_person_and_a_bad_name_or_secret_is_refused(): void
    {
        $setUp = $this->withAuthenticator();
        $other = $this->people->withSignIn();
        $id = $this->factors->authenticatorsOf($setUp['person'])[0]->public_id;

        $this->assertNotNull($this->factors->findAuthenticator($setUp['person'], $id));
        $this->assertNull($this->factors->findAuthenticator($other, $id));
        $this->assertNull($this->factors->findAuthenticator($setUp['person'], 'not an id'));
        $secret = $this->factors->newAuthenticator($other)->secret;
        $this->assertArrayHasKey('name', $this->refusal($this->factors->setUpAuthenticator($other, '  ', $secret, $this->codes->getCurrentOtp($secret)))->fields);
        $this->assertArrayHasKey('secret', $this->refusal($this->factors->setUpAuthenticator($other, 'Phone', 'tooShort', '123456'))->fields);
        $this->assertFalse($this->factors->isSetUp($other));
    }

    /**
     * A six-digit code the secret does not make now, nor in the steps beside now.
     *
     * @param  string  $secret  The secret.
     */
    private function wrongCode(string $secret): string
    {
        $step = (int) $this->codes->getTimestamp();
        $near = [$this->codes->oathTotp($secret, $step - 1), $this->codes->oathTotp($secret, $step), $this->codes->oathTotp($secret, $step + 1)];
        $code = 0;
        while (in_array(sprintf('%06d', $code), $near, true)) {
            $code++;
        }

        return sprintf('%06d', $code);
    }

    /**
     * The refusal an answer is, or a failure.
     *
     * @param  FactorSetUp|Refusal  $answer  The answer.
     */
    private function refusal(FactorSetUp|Refusal $answer): Refusal
    {
        $this->assertInstanceOf(Refusal::class, $answer);

        return $answer;
    }
}
