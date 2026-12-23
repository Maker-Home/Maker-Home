<?php

declare(strict_types=1);

namespace Tests\Unit\SecondFactor;

use App\Enums\SecondFactor\SecondFactorType;
use App\Enums\SignIn\SignInFactor;
use App\Services\SecondFactor\SecondFactorService;
use PHPUnit\Framework\TestCase;

/**
 * The second factor part's plain values: the factor a session records, and a recovery code's fingerprint
 * (SEC-2, SEC-21).
 */
final class SecondFactorValuesTest extends TestCase
{
    public function test_a_recovery_code_stands_in_for_the_app_and_a_passkey_is_its_own_factor(): void
    {
        $this->assertSame(SignInFactor::AuthenticatorCode, SecondFactorType::AuthenticatorCode->signInFactor());
        $this->assertSame(SignInFactor::AuthenticatorCode, SecondFactorType::RecoveryCode->signInFactor());
        $this->assertSame(SignInFactor::PasskeyOrSecurityKey, SecondFactorType::PasskeyOrSecurityKey->signInFactor());
    }

    public function test_a_recovery_codes_fingerprint_ignores_how_it_is_typed_and_never_holds_it(): void
    {
        $fingerprint = SecondFactorService::fingerprint('abcde-fghjk-mnpqr-stuvw');

        $this->assertSame(hash('sha256', 'abcdefghjkmnpqrstuvw'), $fingerprint);
        $this->assertSame($fingerprint, SecondFactorService::fingerprint(' ABCDE FGHJK MNPQR STUVW '));
        $this->assertNotSame($fingerprint, SecondFactorService::fingerprint('abcde-fghjk-mnpqr-stuvx'));
        $this->assertStringNotContainsString('abcde', $fingerprint);
    }

    public function test_an_answer_that_is_not_a_public_key_credential_is_none(): void
    {
        $this->assertNull(SecondFactorService::credentialOf('not json'));
        $this->assertNull(SecondFactorService::credentialOf('{"id":"x"}'));
    }
}
