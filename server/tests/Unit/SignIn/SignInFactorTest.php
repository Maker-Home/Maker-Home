<?php

declare(strict_types=1);

namespace Tests\Unit\SignIn;

use App\Enums\SignIn\SignInFactor;
use PHPUnit\Framework\TestCase;

/**
 * The factors a session records (docs/design.md API-15, SEC-2): each in a column of its own, and only an
 * authenticator code and a passkey or security key are second factors; a development sign-in (OPS-37) is
 * not one.
 */
final class SignInFactorTest extends TestCase
{
    public function test_each_factor_has_a_column_of_its_own(): void
    {
        $columns = array_map(static fn (SignInFactor $factor): string => $factor->column(), SignInFactor::cases());

        $this->assertSame($columns, array_unique($columns));
        $this->assertSame(['password', 'emailedLink', 'authenticatorCode', 'passkeyOrSecurityKey', 'developmentSignIn'], array_map(static fn (SignInFactor $factor): string => $factor->value, SignInFactor::cases()));
    }

    public function test_only_an_authenticator_code_and_a_passkey_are_second_factors(): void
    {
        $second = array_values(array_filter(SignInFactor::cases(), static fn (SignInFactor $factor): bool => $factor->isSecondFactor()));

        $this->assertSame([SignInFactor::AuthenticatorCode, SignInFactor::PasskeyOrSecurityKey], $second);
    }
}
