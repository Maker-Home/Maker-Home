<?php

declare(strict_types=1);

namespace Tests\Unit\Support\SignIn;

use App\Support\SignIn\TokenGrant;
use PHPUnit\Framework\TestCase;

/**
 * A token grant is read from the token address's answer with its end from the moment it came, goes into the session
 * store and comes back the same, and is due for renewal from half its life, or a little before it ends where its life
 * was not known (API-13).
 */
final class TokenGrantTest extends TestCase
{
    public function test_the_token_addresss_answer_is_read_with_its_end_from_the_moment_it_came(): void
    {
        $now = time();
        $grant = TokenGrant::fromAnswer(['token_type' => 'Bearer', 'expires_in' => 900, 'access_token' => 'access', 'refresh_token' => 'refresh'], $now);

        $this->assertNotNull($grant);
        $this->assertSame('access', $grant->accessToken);
        $this->assertSame('refresh', $grant->refreshToken);
        $this->assertSame($now + 900, $grant->expiresAt);
    }

    public function test_an_answer_that_is_not_a_bearer_token_with_a_renewal_value_is_not_one(): void
    {
        $good = ['token_type' => 'Bearer', 'expires_in' => 900, 'access_token' => 'access', 'refresh_token' => 'refresh'];
        foreach ([
            ['token_type' => 'mac'],
            ['access_token' => ''],
            ['refresh_token' => null],
            ['expires_in' => '900'],
            ['expires_in' => 0],
        ] as $change) {
            $this->assertNull(TokenGrant::fromAnswer([...$good, ...$change], time()), (string) json_encode($change));
        }
        $this->assertNotNull(TokenGrant::fromAnswer([...$good, 'token_type' => 'bearer'], time()));
    }

    public function test_it_goes_into_the_session_store_and_comes_back_the_same(): void
    {
        $grant = new TokenGrant('access', 'refresh', time() + 60);

        $this->assertEquals($grant, TokenGrant::fromStored($grant->toArray()));
        $this->assertNull(TokenGrant::fromStored(['accessToken' => 'access', 'refreshToken' => 'refresh', 'expiresAt' => 'soon']));
    }

    public function test_a_token_from_the_token_address_is_due_for_renewal_from_half_its_life_and_usable_to_its_end(): void
    {
        $now = time();
        $grant = TokenGrant::fromAnswer(['token_type' => 'Bearer', 'expires_in' => 900, 'access_token' => 'access', 'refresh_token' => 'refresh'], $now);
        $this->assertNotNull($grant);

        $this->assertFalse($grant->isDueForRenewal($now + 449));
        $this->assertTrue($grant->isDueForRenewal($now + 450));
        $this->assertTrue($grant->isUsable($now + 899));
        $this->assertFalse($grant->isUsable($now + 900));
        $this->assertEquals($grant, TokenGrant::fromStored($grant->toArray()));
    }

    public function test_one_kept_before_its_life_was_known_is_due_a_little_before_it_ends(): void
    {
        $now = time();
        $grant = TokenGrant::fromStored(['accessToken' => 'access', 'refreshToken' => 'refresh', 'expiresAt' => $now + 900]);
        $this->assertNotNull($grant);

        $this->assertFalse($grant->isDueForRenewal($now + 900 - TokenGrant::RENEW_BEFORE - 1));
        $this->assertTrue($grant->isDueForRenewal($now + 900 - TokenGrant::RENEW_BEFORE));
    }

    public function test_it_is_due_for_renewal_a_little_before_it_ends(): void
    {
        $now = time();
        $grant = new TokenGrant('access', 'refresh', $now + TokenGrant::RENEW_BEFORE + 1);

        $this->assertFalse($grant->isDueForRenewal($now));
        $this->assertTrue($grant->isDueForRenewal($now + 1));
        $this->assertTrue($grant->isDueForRenewal($now + 3600));
    }
}
