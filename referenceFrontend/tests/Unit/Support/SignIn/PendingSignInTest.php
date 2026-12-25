<?php

declare(strict_types=1);

namespace Tests\Unit\Support\SignIn;

use App\Support\SignIn\PendingSignIn;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedRandomSource;

/**
 * A pending sign-in's challenge is the base64url of its secret's SHA-256 as RFC 7636 gives it, and a new one has a
 * secret of 43 characters, never the same twice (API-13).
 */
final class PendingSignInTest extends TestCase
{
    public function test_the_challenge_is_the_base64url_of_the_secrets_sha_256_as_rfc_7636_gives_it(): void
    {
        // RFC 7636, appendix B.
        $pending = new PendingSignIn('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk');

        $this->assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', $pending->challenge());
    }

    public function test_a_new_one_has_a_secret_of_43_characters_and_two_are_never_the_same(): void
    {
        $random = new FixedRandomSource;

        $first = PendingSignIn::start($random);
        $second = PendingSignIn::start($random);

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $first->verifier);
        $this->assertNotSame($first->verifier, $second->verifier);
        $this->assertNotSame($first->verifier, $first->challenge(), 'Only the fingerprint is sent with the ask for a code.');
    }
}
