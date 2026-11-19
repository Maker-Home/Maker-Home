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

        $this->assertSame(SignInRefusal::Refused, $session->current());
        $this->assertSame(1, $store->signOuts);
        $this->assertFalse($session->isSignedIn());
    }

    public function test_after_a_refused_renewal_the_rest_of_the_request_has_no_token_and_is_never_nobody(): void
    {
        $store = new MemorySignInStore($this->grant('old', 10));
        $session = new SignedInSession($store, new FakeAuthorizationServer([SignInRefusal::Refused]), $this->clock);

        $session->current();

        $this->assertSame(SignInRefusal::Refused, $session->current());
        $store->nextRequest();
        $this->assertNull($session->current(), 'The next request is nobody signed in, as it is.');
    }

    public function test_a_renewal_that_went_unanswered_is_not_asked_again_by_the_next_request_while_the_token_lasts(): void
    {
        $now = $this->clock->now()->getTimestamp();
        $store = new MemorySignInStore(new TokenGrant('old', 'refresh', $now + 600, $now + 300));
        $server = new FakeAuthorizationServer([SignInRefusal::Unavailable, $this->grant('new', 900)]);
        $session = new SignedInSession($store, $server, $this->clock);
        $this->clock->advance(300);

        $this->assertSame('old', $session->current());
        $store->nextRequest();
        $this->clock->advance(SignedInSession::RENEWAL_REST_SECONDS - 1);
        $this->assertSame('old', $session->current(), 'The second request sends its call at once.');
        $this->assertCount(1, $server->calls);

        $store->nextRequest();
        $this->clock->advance(1);
        $this->assertSame('new', $session->current());
        $this->assertCount(2, $server->calls);
        $this->assertNull($store->renewalUnansweredAt());
    }

    public function test_a_token_that_ended_after_an_unanswered_renewal_is_renewed_at_once(): void
    {
        $store = new MemorySignInStore($this->grant('old', 10));
        $server = new FakeAuthorizationServer([SignInRefusal::Unavailable, $this->grant('new', 600)]);
        $session = new SignedInSession($store, $server, $this->clock);

        $this->assertSame('old', $session->current());
        $store->nextRequest();
        $this->clock->advance(11);

        $this->assertSame('new', $session->current());
        $this->assertCount(2, $server->calls);
    }

    public function test_a_server_that_cannot_renew_leaves_the_token_while_it_lasts_and_then_no_token_can_be_sent_and_nothing_ends(): void
    {
        $store = new MemorySignInStore($this->grant('old', 10));
        $session = new SignedInSession($store, new FakeAuthorizationServer([SignInRefusal::Unavailable, SignInRefusal::Unavailable]), $this->clock);

        $this->assertSame('old', $session->current());
        $this->clock->advance(20);
        $store->nextRequest();
        $this->assertSame(SignInRefusal::Unavailable, $session->current());
        $this->assertSame(0, $store->signOuts);
        $this->assertTrue($session->isSignedIn());
    }

    public function test_a_renewal_held_back_by_the_servers_limit_keeps_the_sign_in_and_the_token_while_it_lasts(): void
    {
        $store = new MemorySignInStore($this->grant('old', 10));
        $session = new SignedInSession($store, new FakeAuthorizationServer([SignInRefusal::OverLimit, SignInRefusal::OverLimit]), $this->clock);

        $this->assertSame('old', $session->current());
        $this->clock->advance(20);
        $store->nextRequest();
        $this->assertSame(SignInRefusal::Unavailable, $session->current());
        $this->assertSame(0, $store->signOuts);
        $this->assertTrue($session->isSignedIn());
    }

    public function test_a_request_asks_for_a_renewal_once_whatever_it_calls_and_the_next_request_asks_again(): void
    {
        $store = new MemorySignInStore($this->grant('old', 600));
        $server = new FakeAuthorizationServer([SignInRefusal::OverLimit, $this->grant('new', 900)]);
        $session = new SignedInSession($store, $server, $this->clock);
        $this->clock->advance(590);

        $first = $session->current();
        $second = $session->current();
        $this->assertSame('old', $first);
        $this->assertSame('old', $second);
        $this->clock->advance(20);
        $this->assertSame(SignInRefusal::Unavailable, $session->current());
        $this->assertSame(SignInRefusal::Unavailable, $session->notTaken());
        $this->assertCount(1, $server->calls);

        $store->nextRequest();
        $this->assertSame('new', $session->current());
        $this->assertCount(2, $server->calls);
    }

    public function test_a_token_from_the_token_address_is_renewed_from_half_its_life(): void
    {
        $grant = TokenGrant::fromAnswer(['token_type' => 'Bearer', 'expires_in' => 600, 'access_token' => 'old', 'refresh_token' => 'oldRefresh'], $this->clock->now()->getTimestamp());
        $this->assertNotNull($grant);
        $store = new MemorySignInStore($grant);
        $server = new FakeAuthorizationServer([$this->grant('new', 600)]);
        $session = new SignedInSession($store, $server, $this->clock);

        $this->clock->advance(299);
        $this->assertSame('old', $session->current());
        $this->clock->advance(1);
        $this->assertSame('new', $session->current());
        $this->assertSame([['renew', ['oldRefresh']]], $server->calls);
    }

    public function test_a_token_the_api_did_not_take_is_renewed_at_once_and_the_new_one_kept(): void
    {
        $store = new MemorySignInStore($this->grant('old', 600, 'oldRefresh'));
        $server = new FakeAuthorizationServer([$this->grant('new', 600, 'newRefresh')]);

        $this->assertSame('new', (new SignedInSession($store, $server, $this->clock))->notTaken());
        $this->assertSame('newRefresh', $store->grant()?->refreshToken);
        $this->assertSame(0, $store->signOuts);
    }

    public function test_a_token_the_api_did_not_take_whose_renewal_value_is_refused_ends_the_sign_in(): void
    {
        $store = new MemorySignInStore($this->grant('access', 600));

        $this->assertSame(SignInRefusal::Refused, (new SignedInSession($store, new FakeAuthorizationServer([SignInRefusal::Refused]), $this->clock))->notTaken());
        $this->assertSame(1, $store->signOuts);
        $this->assertNull($store->grant());
    }

    public function test_a_token_the_api_did_not_take_while_the_frontends_own_key_is_refused_keeps_the_sign_in(): void
    {
        $store = new MemorySignInStore($this->grant('access', 600));
        $session = new SignedInSession($store, new FakeAuthorizationServer([SignInRefusal::Unavailable]), $this->clock);

        $this->assertSame(SignInRefusal::Unavailable, $session->notTaken());
        $this->assertSame(0, $store->signOuts);
        $this->assertSame('access', $session->current());
    }

    public function test_ending_the_sign_in_here_signs_the_browser_out(): void
    {
        $store = new MemorySignInStore($this->grant('access', 600));

        (new SignedInSession($store, new FakeAuthorizationServer, $this->clock))->refused();

        $this->assertSame(1, $store->signOuts);
        $this->assertNull($store->grant());
    }

    public function test_the_token_held_is_given_as_it_is_when_due_for_renewal_and_nothing_is_renewed(): void
    {
        $store = new MemorySignInStore($this->grant('old', 10, 'oldRefresh'));
        $server = new FakeAuthorizationServer([$this->grant('new', 600, 'newRefresh')]);
        $session = new SignedInSession($store, $server, $this->clock);

        $this->assertNull((new SignedInSession(new MemorySignInStore, $server, $this->clock))->held(), 'Nobody signed in holds no token.');
        $this->assertSame('old', $session->held());
        $this->assertSame([], $server->calls);
        $this->assertSame('oldRefresh', $store->grant()?->refreshToken);
        $this->assertSame('new', $session->current(), 'The same token is renewed for a call a person made.');
    }

    public function test_a_held_token_that_ran_out_cannot_be_sent_and_ends_nothing(): void
    {
        $store = new MemorySignInStore($this->grant('old', 10, 'oldRefresh'));
        $server = new FakeAuthorizationServer([SignInRefusal::Refused]);
        $session = new SignedInSession($store, $server, $this->clock);
        $this->clock->advance(10);

        $this->assertSame(SignInRefusal::Unavailable, $session->held());
        $this->assertSame([], $server->calls);
        $this->assertSame(0, $store->signOuts);
        $this->assertSame('oldRefresh', $store->grant()?->refreshToken);
    }

    public function test_after_the_sign_in_ended_in_the_request_no_token_is_held(): void
    {
        $store = new MemorySignInStore($this->grant('old', 10));
        $session = new SignedInSession($store, new FakeAuthorizationServer([SignInRefusal::Refused]), $this->clock);

        $session->current();

        $this->assertSame(SignInRefusal::Refused, $session->held());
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
