<?php

declare(strict_types=1);

namespace Tests\Feature\FrontendSignInLinks;

use App\Enums\RateLimits\SecurityEventKind;
use App\Services\SignInPages\KeyAttemptLimits;
use App\Support\SignInPages\KeyAttemptSettings;
use App\Support\SignInPages\SignInPagesNotices;
use Illuminate\Cache\RateLimiter;
use Illuminate\Queue\Events\JobQueueing;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FirstParty\MarkedFrontend;

/**
 * The key's own number of link requests an hour, through the operation (docs/design.md SEC-28, SEC-63,
 * R296). Every browser of a site comes through its one key, so from the frontend's own server, where the
 * key is established, a stranger who spends the key's hour stops nobody: the key's total past its number
 * writes one error line for the key and the link goes. From a connection address new to the key, the key
 * used from somewhere else, a browser not known to the address typed is refused `overLimit` with
 * `Retry-After` past the number, but for each address's one link an interval, the last way in. A browser
 * that signed in with the address goes on; another key has a number of its own. A request is counted
 * before the link is asked, outside any transaction, so calls sent together are each counted before any
 * goes on; and a refused one gives its place back.
 */
final class KeyLimitsTest extends FrontendSignInLinksTestCase
{
    /** The error line a key past its number writes. */
    private const string PAST_NUMBER = 'A frontend\'s key is past its number of link requests for browsers not known to the address';

    public function test_a_stranger_who_spends_the_key_hour_from_the_frontend_server_stops_no_unknown_browser(): void
    {
        $person = $this->people->withSignIn();
        $address = $this->addressOf($person);
        $this->pass('linkRequests', ['address' => 'someone-'.bin2hex(random_bytes(4)).'@example.org', 'kind' => 'passwordReset'])->assertStatus(202);
        $this->settings->set(KeyAttemptSettings::LINK_REQUESTS_PER_HOUR, 1);
        foreach (range(1, 3) as $try) {
            $this->pass('linkRequests', ['address' => 'made-up-'.$try.'-'.bin2hex(random_bytes(4)).'@example.org', 'kind' => 'passwordReset'])->assertStatus(202);
        }
        $this->statedAddress = self::randomAddress('2001:db8:42', '9');

        $secret = $this->linkFor($address, 'signIn', SignInPagesNotices::SIGN_IN_LINK);

        $this->assertNotSame('', $secret, 'An unknown browser still gets its link.');
        $this->assertSame(4, $this->eventsAbout($this->frontend), 'Each ask past the number is counted against the key.');
        $this->assertSame(1, $this->linesOf('error'), 'One error line for the key in the window.');
        $this->assertSame(3, $this->linesOf('warning'), 'The rest of the window is written at warning.');
    }

    public function test_from_an_address_new_to_the_key_past_its_number_only_each_address_last_way_goes(): void
    {
        $person = $this->people->withSignIn();
        $address = $this->addressOf($person);
        $known = $this->handleOf($this->press($this->opened($this->linkFor($address, 'signIn', SignInPagesNotices::SIGN_IN_LINK))));
        $this->settings->set(KeyAttemptSettings::LINK_REQUESTS_PER_HOUR, 1);
        $jobs = $this->waitingJobs();
        $first = 'someone-'.bin2hex(random_bytes(4)).'@example.org';
        $second = 'someone-else-'.bin2hex(random_bytes(4)).'@example.org';

        $lastWay = $this->elsewhere(['address' => $first, 'kind' => 'passwordReset']);
        $refused = $this->elsewhere(['address' => $first, 'kind' => 'passwordReset']);
        $otherAddress = $this->elsewhere(['address' => $second, 'kind' => 'signIn']);
        $knownAsks = $this->elsewhere(['address' => $address, 'kind' => 'signIn'], $known);
        $atHome = $this->pass('linkRequests', ['address' => 'third-'.bin2hex(random_bytes(4)).'@example.org', 'kind' => 'signIn']);
        $holder = $this->frontend;
        $this->frontend = $this->frontends->make();
        $otherKeyAsks = $this->pass('linkRequests', ['address' => $first, 'kind' => 'signIn']);

        $lastWay->assertStatus(202);
        $refused->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertGreaterThan(0, (int) $refused->headers->get('Retry-After'));
        $otherAddress->assertStatus(202);
        $knownAsks->assertStatus(202);
        $atHome->assertStatus(202);
        $otherKeyAsks->assertStatus(202);
        $this->assertSame($jobs + 5, $this->waitingJobs(), 'The refused ask pushed nothing.');
        $this->assertSame(4, $this->eventsAbout($holder));
    }

    /**
     * Ask a link through the test's frontend's key from a connection address new to it.
     *
     * @param  array<string, mixed>  $body  The body.
     * @param  ?string  $handle  The browser's handle; null to state none.
     * @return TestResponse<Response>
     */
    private function elsewhere(array $body, ?string $handle = null): TestResponse
    {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77']);
        $response = $this->pass('linkRequests', $body, $handle);
        $this->withServerVariables([]);

        return $response;
    }

    /**
     * How many lines past its number a key wrote at a level.
     *
     * @param  string  $level  The level.
     */
    private function linesOf(string $level): int
    {
        return count(array_filter($this->log->messages($level), static fn (string $message): bool => $message === self::PAST_NUMBER));
    }

    public function test_a_link_request_is_counted_before_the_link_is_asked_and_a_refused_one_gives_its_place_back(): void
    {
        $this->settings->set(KeyAttemptSettings::LINK_REQUESTS_PER_HOUR, 1);
        $limiter = $this->app->make(RateLimiter::class);
        $count = KeyAttemptLimits::limiterKey('linkRequests', $this->frontend->key->public_id);
        $countedWhenAsked = [];
        $this->app->make('events')->listen(JobQueueing::class, static function () use ($limiter, $count, &$countedWhenAsked): void {
            $countedWhenAsked[] = $limiter->attempts($count);
        });

        $typed = 'someone-'.bin2hex(random_bytes(4)).'@example.org';

        $asked = $this->pass('linkRequests', ['address' => 'someone-'.bin2hex(random_bytes(4)).'@example.org', 'kind' => 'signIn']);
        $lastWay = $this->elsewhere(['address' => $typed, 'kind' => 'signIn']);
        $refused = $this->elsewhere(['address' => $typed, 'kind' => 'signIn']);

        $asked->assertStatus(202);
        $lastWay->assertStatus(202);
        $this->assertSame([1, 1], $countedWhenAsked, 'The request was counted before its link was asked, where a call sent beside it would have seen it, and the last way in held no place.');
        $refused->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertSame(1, $limiter->attempts($count), 'The refused request gave its place back.');
    }

    /**
     * How many link requests past its number a frontend's key was counted for.
     *
     * @param  MarkedFrontend  $frontend  The frontend.
     */
    private function eventsAbout(MarkedFrontend $frontend): int
    {
        return (int) DB::table('security_events')->where('kind', SecurityEventKind::KeyLinkRequestsOverLimit->value)->where('subject', $frontend->key->public_id)->sum('count');
    }
}
