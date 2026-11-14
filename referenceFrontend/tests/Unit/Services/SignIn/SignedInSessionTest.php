<?php

declare(strict_types=1);

namespace Tests\Unit\Services\SignIn;

use App\Enums\SignInRefusal;
use App\Services\SignIn\SignedInSession;
use App\Support\SignIn\TokenGrant;
use Carbon\CarbonImmutable;
use PHPUnit\Framework\TestCase;
use Tests\Support\FakeAuthorizationServer;
use Tests\Support\FixedClock;
use Tests\Support\MemorySignInStore;

final class SignedInSessionTest extends TestCase
{
    private FixedClock $clock;

    public function test_nobody_signed_in_has_no_token(): void
    {
        $session = new SignedInSession(new MemorySignInStore, new FakeAuthorizationServer, $this->clock);

        $this->assertFalse($session->isSignedIn());
        $this->assertNull($session->current());
    }

    public function test_a_token_that_is_not_due_is_used_as_it_is(): void
    {
        $server = new FakeAuthorizationServer;
        $session = new SignedInSession(new MemorySignInStore($this->grant('access', 600)), $server, $this->clock);

        $this->assertTrue($session->isSignedIn());
        $this->assertSame('access', $session->current());
        $this->assertSame([], $server->calls);
    }

    public function test_a_token_that_is_due_is_renewed_and_the_new_one_kept(): void
    {
        $store = new MemorySignInStore($this->grant('old', 10, 'oldRefresh'));
        $server = new FakeAuthorizationServer([$this->grant('new', 600, 'newRefresh')]);

        $this->assertSame('new', (new SignedInSession($store, $server, $this->clock))->current());
        $this->assertSame([['renew', ['oldRefresh']]], $server->calls);
        $this->assertSame('newRefresh', $store->grant()?->refreshToken);
    }

    public function test_a_refused_renewal_ends_the_sign_in(): void
    {
        $store = new MemorySignInStore($this->grant('old', 10));
        $session = new SignedInSession($store, new FakeAuthorizationServer([SignInRefusal::Refused]), $this->clock);

        $this->assertNull($session->current());
        $this->assertSame(1, $store->signOuts);
        $this->assertFalse($session->isSignedIn());
    }

    public function test_a_server_that_cannot_renew_leaves_the_token_while_it_lasts_and_ends_nothing(): void
    {
        $store = new MemorySignInStore($this->grant('old', 10));
        $session = new SignedInSession($store, new FakeAuthorizationServer([SignInRefusal::Unavailable, SignInRefusal::Unavailable]), $this->clock);

        $this->assertSame('old', $session->current());
        $this->clock->advance(20);
        $this->assertNull($session->current());
        $this->assertSame(0, $store->signOuts);
        $this->assertTrue($session->isSignedIn());
    }

    public function test_a_renewal_held_back_by_the_servers_limit_keeps_the_sign_in_and_the_token_while_it_lasts(): void
    {
        $store = new MemorySignInStore($this->grant('old', 10));
        $session = new SignedInSession($store, new FakeAuthorizationServer([SignInRefusal::OverLimit, SignInRefusal::OverLimit]), $this->clock);

        $this->assertSame('old', $session->current());
        $this->clock->advance(20);
        $this->assertNull($session->current());
        $this->assertSame(0, $store->signOuts);
        $this->assertTrue($session->isSignedIn());
    }

    public function test_a_token_the_api_no_longer_takes_ends_the_sign_in(): void
    {
        $store = new MemorySignInStore($this->grant('access', 600));

        (new SignedInSession($store, new FakeAuthorizationServer, $this->clock))->refused();

        $this->assertSame(1, $store->signOuts);
        $this->assertNull($store->grant());
    }

    #[\Override]
    protected function setUp(): void
    {
        $this->clock = new FixedClock(CarbonImmutable::now('UTC'));
    }

    /**
     * A token that ends some seconds from the clock's moment.
     *
     * @param  string  $accessToken  The token.
     * @param  int  $lastsFor  Seconds until it ends.
     * @param  string  $refreshToken  Its renewal value.
     */
    private function grant(string $accessToken, int $lastsFor, string $refreshToken = 'refresh'): TokenGrant
    {
        return new TokenGrant($accessToken, $refreshToken, $this->clock->now()->getTimestamp() + $lastsFor);
    }
}
