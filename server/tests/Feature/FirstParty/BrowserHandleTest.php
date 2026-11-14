<?php

declare(strict_types=1);

namespace Tests\Feature\FirstParty;

use App\Enums\RateLimits\SecurityEventKind;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\FirstParty\FirstPartySettings;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\FirstParty\FirstPartySampleOperations;
use Tests\Support\FirstParty\Operations\PassOnSample;
use Tests\Support\MemoryLogger;

/**
 * The browser's handle (docs/design.md API-16, SEC-21, R96, R128): a call with no handle opens a
 * session through its key and is answered its handle; the handle names that session on the next call,
 * and nothing else does: a handle stated under another key, one with no row, and a session born at the
 * server's pages are each replaced by a new session, the old fingerprint kept for a second press. No
 * cookie is read or set. One browser's calls are answered one at a time, and the browsers one key may
 * open in a minute are counted.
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

    public function test_a_key_past_its_browsers_a_minute_is_refused_a_new_one_and_alerts_once_while_its_browsers_go_on(): void
    {
        $log = new MemoryLogger;
        $this->app->instance(LoggerInterface::class, $log);
        $this->settings->set(FirstPartySettings::BROWSERS_PER_KEY_PER_MINUTE, 2);
        $known = $this->handleOf($this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers()));
        $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers())->assertStatus(200);
        $sessions = DB::table('sessions')->count();

        $refused = $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers());
        $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers('never'.str_repeat('x', 35)))->assertStatus(429);

        $refused->assertStatus(429)->assertJsonPath('error.code', 'overLimit');
        $this->assertNotNull($refused->headers->get('Retry-After'));
        $this->assertNull($refused->headers->get(FirstPartyCall::HANDLE_HEADER));
        $this->assertSame($sessions, DB::table('sessions')->count(), 'No session is opened past the number.');
        $this->assertSame(2, (int) DB::table('security_events')->where('kind', SecurityEventKind::KeyBrowsersOverLimit->value)->where('subject', $this->frontend->key->public_id)->sum('count'));
        $this->assertSame(['A frontend\'s key opened more browsers\' sessions in a minute than its number'], $log->messages('error'), 'The first refusal of the minute alerts, once.');
        $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers($known))->assertStatus(200);
        $this->travel(61)->seconds();
        $this->callOperation('POST', FirstPartySampleOperations::PASS_ON, headers: $this->frontend->headers())->assertStatus(200);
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
