<?php

declare(strict_types=1);

namespace Tests\Feature\FirstParty;

use App\Enums\RateLimits\SecurityEventType;
use App\Services\FirstParty\KeyBrowserLimit;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\FirstParty\FirstPartySettings;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Session\DatabaseSessionHandler;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FirstParty\FirstPartySampleOperations;
use Tests\Support\FirstParty\FrontendSignIn\KeepAndRefuseSample;
use Tests\Support\FirstParty\FrontendSignIn\PassOnSample;
use Tests\Support\FirstParty\LockProbe;
use Tests\Support\FirstParty\LockProbingSessions;
use Tests\Support\MemoryLogger;

/**
 * The browser's handle (docs/design.md API-16, SEC-21, R96, R128): a call with no handle opens a
 * session through its key and is answered its handle; the handle names that session on the next call,
 * and nothing else does: a handle stated under another key, one with no row, and a session born at the
 * server's pages are each replaced by a new session, the old fingerprint kept for a second press. No
 * cookie is read or set. A new session is kept only where its call left something in it and did not
 * fail. One browser's calls are answered one at a time, from before the session is read until after it
 * is written. The browsers one key keeps in a minute are counted, and refused past the number only from
 * an address the key is not established at. A handle a sign-in replaced is dead, and the rows past
 * their life are purged by the store's lottery.
 */
final class BrowserHandleTest extends FirstPartyTestCase
{
    public function test_a_call_with_no_handle_opens_a_session_and_the_handle_names_it_on_the_next(): void
    {
        $first = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers());
        $handle = $this->handleOf($first);

        $second = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers($handle));

        $this->assertSame($handle, $this->handleOf($second));
        $this->assertNull($second->json('pressedAs'), 'A handle the server gave is no replacement.');
        $this->assertSame(2, $this->callsCountedIn($handle), 'The session kept what the first call wrote.');
        $this->assertSame([], $second->headers->getCookies(), 'No cookie is set on an answer.');
    }

    public function test_a_handle_stated_under_another_key_is_replaced_and_its_session_is_left_as_it_was(): void
    {
        $other = $this->frontends->make();
        $theirs = $this->handleOf($this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $other->headers()));

        $response = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers($theirs));

        $this->assertReplaced($theirs, $response);
        $this->assertSame(1, $this->callsCountedIn($theirs), 'The other key\'s session is untouched.');
    }

    public function test_a_handle_with_no_row_is_replaced(): void
    {
        $never = str_repeat('aB3', 13).'x';
        $this->assertFalse($this->hasRow($never));

        $response = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers($never));

        $this->assertReplaced($never, $response);
        $this->assertFalse($this->hasRow($never), 'An unknown handle is never adopted.');
    }

    public function test_a_handle_of_another_form_is_replaced_by_one_of_the_form_the_contract_describes(): void
    {
        $first = $this->handleOf($this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers()));
        $this->assertMatchesRegularExpression('/'.FirstPartyCall::HANDLE_PATTERN.'/D', $first, 'The handle an answer gives has the form the contract describes.');

        foreach (['longer' => $first.'x', 'shorter' => substr($first, 1), 'with a sign' => substr($first, 1).'-', 'with a line after it' => $first."\n"] as $what => $stated) {
            $response = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers($stated));

            $response->assertStatus(200);
            $this->assertNotSame($first, $this->handleOf($response), "A handle {$what} names no session.");
            $this->assertMatchesRegularExpression('/'.FirstPartyCall::HANDLE_PATTERN.'/D', $this->handleOf($response));
        }
        $this->assertSame(1, $this->callsCountedIn($first), 'The session the handle names was left as it was.');
    }

    public function test_a_session_born_at_the_server_pages_is_not_a_handle(): void
    {
        $page = $this->call('GET', '/signIn', [], [], [], ['REMOTE_ADDR' => '2001:db8:31::7', 'HTTP_ACCEPT' => 'text/html']);
        $pagesSession = null;
        foreach ($page->headers->getCookies() as $cookie) {
            $pagesSession = $cookie->getValue();
        }
        $this->assertIsString($pagesSession);
        $this->assertTrue($this->hasRow($pagesSession));

        $response = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers($pagesSession));

        $this->assertReplaced($pagesSession, $response);
    }

    public function test_a_cookie_on_a_call_is_never_read_as_the_browser(): void
    {
        $handle = $this->handleOf($this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers()));
        $server = $this->transformHeadersToServerVars($this->frontend->headers());

        $response = $this->call('POST', FirstPartySampleOperations::PASS_ON, [], ['__Host-mhSignIn' => $handle, 'mhBrowser' => $handle], [], $server);

        $response->assertStatus(200)->assertJsonPath('cookieSeen', false);
        $this->assertNotSame($handle, $this->handleOf($response), 'A handle sent as a cookie names no browser.');
    }

    public function test_a_call_waits_for_the_browsers_call_before_it_and_is_answered_unavailable_past_the_wait(): void
    {
        $handle = $this->handleOf($this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers()));
        $this->app->make('config')->set('session.block_wait_seconds', 0);
        $store = $this->app->make(CacheFactory::class)->store()->getStore();
        $this->assertInstanceOf(LockProvider::class, $store);
        $held = $store->lock('session:'.$handle, 60);
        $this->assertTrue($held->get());

        $waited = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers($handle));

        $waited->assertStatus(503)->assertJsonPath('error.code', 'unavailable');
        $this->assertNotNull($waited->headers->get('Retry-After'));
        $this->assertSame(1, $this->callsCountedIn($handle), 'Nothing of the session was read or written.');

        $held->release();
        $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers($handle))->assertStatus(200);
        $this->assertSame(2, $this->callsCountedIn($handle), 'Once the call before it ends, it is answered.');
    }

    public function test_from_the_address_its_key_is_established_at_a_frontend_past_its_browsers_a_minute_is_never_refused_and_alerts_once(): void
    {
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $this->settings->set(FirstPartySettings::BROWSERS_PER_KEY_PER_MINUTE, 2);

        foreach ([1, 2, 3, 4] as $browser) {
            $response = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers());

            $response->assertStatus(200);
            $this->assertTrue($this->hasRow($this->handleOf($response)), "Browser {$browser} is opened.");
        }

        $this->assertSame(2, $this->browsersOverLimit(), 'Each browser past the number is counted as a security event.');
        $this->assertSame([KeyBrowserLimit::PAST_LINE], array_values(array_filter($log->messages('error'), static fn (string $line): bool => str_contains($line, 'browsers'))), 'The first past the number in the minute alerts, once.');
    }

    public function test_from_an_address_new_to_its_key_a_frontend_past_its_browsers_a_minute_is_refused_a_new_one_and_alerts_once_while_its_browsers_go_on(): void
    {
        $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers())->assertStatus(200);
        $log = new MemoryLogger;
        $this->swap(LoggerInterface::class, $log);
        $this->settings->set(FirstPartySettings::BROWSERS_PER_KEY_PER_MINUTE, 2);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.23']);
        $known = $this->handleOf($this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers()));
        $sessions = DB::table('laravel_sessions')->count();

        $refused = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers());
        $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers('never'.str_repeat('x', 35)))->assertStatus(429);

        $refused->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertNotNull($refused->headers->get('Retry-After'));
        $this->assertNull($refused->headers->get(FirstPartyCall::HANDLE_HEADER));
        $this->assertSame($sessions, DB::table('laravel_sessions')->count(), 'No session is opened past the number.');
        $this->assertSame(2, $this->browsersOverLimit());
        $this->assertSame([KeyBrowserLimit::REFUSED_LINE], array_values(array_filter($log->messages('error'), static fn (string $line): bool => str_contains($line, 'browsers'))), 'The first refusal of the minute alerts, once.');
        $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers($known))->assertStatus(200);
        $this->withServerVariables([]);
        $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers())->assertStatus(200);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.23']);
        $this->travel(61)->seconds();
        $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers())->assertStatus(200);
    }

    public function test_a_call_that_leaves_nothing_in_a_new_session_keeps_no_row_answers_no_handle_and_spends_none_of_the_keys_number(): void
    {
        $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers())->assertStatus(200);
        $this->travel(61)->seconds();
        $this->settings->set(FirstPartySettings::BROWSERS_PER_KEY_PER_MINUTE, 1);
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.24']);
        $sessions = DB::table('laravel_sessions')->count();

        foreach ([1, 2, 3] as $call) {
            $nothing = $this->callOperation('POST', FirstPartySampleOperations::LEAVE_NOTHING, headers: $this->frontend->headers());

            $nothing->assertStatus(200);
            $this->assertNull($nothing->headers->get(FirstPartyCall::HANDLE_HEADER), "Call {$call} left nothing and is given no handle.");
        }
        $this->assertSame($sessions, DB::table('laravel_sessions')->count(), 'No row is kept for a call that left nothing.');

        $kept = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers());

        $kept->assertStatus(200);
        $this->assertTrue($this->hasRow($this->handleOf($kept)), 'The calls that left nothing spent none of the number.');
        $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers())->assertStatus(429);
    }

    public function test_a_call_that_fails_on_a_new_session_keeps_no_row_and_answers_no_handle_whatever_it_left(): void
    {
        $sessions = DB::table('laravel_sessions')->count();
        $signedIn = $this->callers->signedIn();

        $refused = $this->callOperation('POST', FirstPartySampleOperations::KEEP_AND_REFUSE, headers: $this->frontend->headers());
        $nobody = $this->callOperation('GET', FirstPartySampleOperations::READ_OWN, headers: $this->frontend->headers(more: $signedIn['headers']));

        $refused->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
        $nobody->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
        $this->assertNull($refused->headers->get(FirstPartyCall::HANDLE_HEADER));
        $this->assertNull($nobody->headers->get(FirstPartyCall::HANDLE_HEADER));
        $this->assertSame($sessions, DB::table('laravel_sessions')->count());
    }

    public function test_a_known_browsers_session_is_written_whatever_its_call_answered(): void
    {
        $handle = $this->handleOf($this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers()));

        $refused = $this->callOperation('POST', FirstPartySampleOperations::KEEP_AND_REFUSE, headers: $this->frontend->headers($handle));

        $refused->assertStatus(401);
        $this->assertSame($handle, $this->handleOf($refused));
        $this->assertTrue($this->valueIn($handle, KeepAndRefuseSample::KEPT), 'What a call on a known browser left is kept.');
    }

    public function test_a_call_that_wins_the_lottery_purges_the_rows_past_their_life_and_one_that_does_not_leaves_them(): void
    {
        $lifetime = (int) $this->app->make('config')->get('session.lifetime');
        $old = str_repeat('Old', 13).'x';
        DB::table('laravel_sessions')->insert(['id' => $old, 'payload' => base64_encode(serialize([])), 'last_activity' => $this->app->make(ClockInterface::class)->now()->getTimestamp() - $lifetime * 60 - 10]);

        $this->app->make('config')->set('session.lottery', [0, 1]);
        $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers())->assertStatus(200);
        $this->assertTrue($this->hasRow($old), 'A call that loses the lottery purges nothing.');

        $this->app->make('config')->set('session.lottery', [1, 1]);
        $kept = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers());

        $this->assertFalse($this->hasRow($old), 'A row past its life is purged.');
        $this->assertTrue($this->hasRow($this->handleOf($kept)), 'The row just written is kept.');
    }

    public function test_the_browsers_session_is_held_from_before_it_is_read_until_after_it_is_written(): void
    {
        $handle = $this->handleOf($this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers()));
        $probe = $this->app->make(LockProbe::class);
        $sessions = null;
        $manager = $this->app->make('session');
        $manager->extend('probing', function () use ($manager, $probe, &$sessions): LockProbingSessions {
            $database = $manager->driver('database')->getHandler();
            if (! $database instanceof DatabaseSessionHandler) {
                throw new \LogicException('The test runs on the database store.');
            }
            $sessions = new LockProbingSessions($database, $probe);

            return $sessions;
        });
        $this->app->make('config')->set('session.driver', 'probing');

        $response = $this->callOperation('POST', FirstPartySampleOperations::LOCK_PROBE, headers: $this->frontend->headers($handle));

        $response->assertStatus(200)->assertJsonPath('lockFree', false);
        $this->assertInstanceOf(LockProbingSessions::class, $sessions);
        $this->assertSame([['read', $handle, false], ['write', $handle, false]], $sessions->seen, 'The lock is held when the session is read and when it is written.');
        $this->assertTrue($probe->isFree($handle), 'The lock is let go once the call is answered.');
    }

    public function test_a_handle_a_sign_in_replaced_signs_nobody_in(): void
    {
        $signedIn = $this->callers->signedIn();
        $old = $this->frontends->handle($this->frontend);
        $new = $this->frontends->signInOn($this->frontend, $old, $signedIn['session']);
        $this->assertNotSame($old, $new, 'A sign-in gives the browser a new handle.');

        $stale = $this->callOperation('GET', FirstPartySampleOperations::READ_OWN, headers: $this->frontend->headers($old, $signedIn['headers']));
        $current = $this->callOperation('GET', FirstPartySampleOperations::READ_OWN, headers: $this->frontend->headers($new, $signedIn['headers']));

        $stale->assertStatus(401)->assertJsonPath('error.code', 'signInNeeded');
        $this->assertFalse($this->hasRow($old), 'The old handle\'s session is gone.');
        $current->assertStatus(200);
    }

    public function test_the_layer_opens_no_transaction_for_an_operation_that_keeps_its_own(): void
    {
        $own = $this->callOperation('POST', FirstPartySampleOperations::OWN_TRANSACTIONS, headers: $this->frontend->headers());
        $layers = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers());

        $own->assertStatus(200)->assertJsonPath('openTransactions', 0)->assertJsonPath('actorCause', 'frontendSignIn');
        $layers->assertStatus(200)->assertJsonPath('openTransactions', 1);
    }

    /**
     * Assert an answer replaced a handle: a new one, and the old one's fingerprint kept for the call.
     *
     * @param  string  $stated  The handle stated.
     * @param  TestResponse<Response>  $response  The answer.
     */
    private function assertReplaced(string $stated, TestResponse $response): void
    {
        $response->assertStatus(200);
        $new = $this->handleOf($response);
        $this->assertNotSame($stated, $new);
        $this->assertTrue($this->hasRow($new));
        $this->assertSame(hash('sha256', $stated), $response->json('pressedAs'));
        $this->assertSame(1, $this->callsCountedIn($new), 'The new session starts empty.');
    }

    /**
     * How many calls past its browsers' number the test's frontend's key has made, as security events.
     */
    private function browsersOverLimit(): int
    {
        return (int) DB::table('security_events')->where('type', SecurityEventType::KeyBrowsersOverLimit->value)->where('subject', $this->frontend->key->public_id)->sum('count');
    }

    /**
     * Whether the session a handle names holds a value under a key, read through the store as a new call would.
     *
     * @param  string  $handle  The handle.
     * @param  string  $key  The session key.
     */
    private function valueIn(string $handle, string $key): bool
    {
        $this->app->make('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $store = $this->app->make('session')->driver();
        $store->setId($handle);
        $store->start();

        return $store->get($key) === true;
    }

    /**
     * How many calls the session a handle names counted, read through the store as a new call would.
     *
     * @param  string  $handle  The handle.
     */
    private function callsCountedIn(string $handle): mixed
    {
        $this->app->make('session')->forgetDrivers();
        $this->app->forgetInstance('session.store');
        $store = $this->app->make('session')->driver();
        $store->setId($handle);
        $store->start();

        return $store->get(PassOnSample::COUNT);
    }
}
