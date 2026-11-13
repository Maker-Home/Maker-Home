<?php

declare(strict_types=1);

namespace Tests\Unit\Support\SignIn;

use App\Support\SignIn\PendingSignIn;
use PHPUnit\Framework\TestCase;
use Tests\Support\FixedRandomSource;

final class PendingSignInTest extends TestCase
{
    public function test_the_challenge_is_the_base64url_of_the_secrets_sha_256_as_rfc_7636_gives_it(): void
    {
        // RFC 7636, appendix B.
        $pending = new PendingSignIn('dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk', 'state', '/');

        $this->assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', $pending->challenge());
    }

    public function test_a_new_one_has_a_secret_of_43_characters_and_a_different_state(): void
    {
        $pending = PendingSignIn::start(new FixedRandomSource, '/portal');

        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $pending->verifier);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', $pending->state);
        $this->assertNotSame($pending->verifier, $pending->state);
        $this->assertSame('/portal', $pending->returnTo);
    }

    public function test_only_its_own_state_matches(): void
    {
        $pending = PendingSignIn::start(new FixedRandomSource, '/');

        $this->assertTrue($pending->matches($pending->state));
        $this->assertFalse($pending->matches($pending->state.'x'));
        $this->assertFalse($pending->matches(''));
    }

    public function test_it_goes_into_the_session_store_and_comes_back_the_same(): void
    {
        $pending = PendingSignIn::start(new FixedRandomSource, '/admin');

        $this->assertEquals($pending, PendingSignIn::fromStored($pending->toArray()));
        $this->assertNull(PendingSignIn::fromStored(['verifier' => 'v', 'state' => 's']));
    }
}
