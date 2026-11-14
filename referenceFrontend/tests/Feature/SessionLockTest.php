<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\Api\HttpApiTransport;
use App\Services\Api\RequestDeadline;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The lock on a browser's session (docs/design.md SEC-21, R128; config/session.php): it outlasts the
 * longest a request may run, a request waits for it no longer than it lasts and less than the web
 * server's limit, every call a request makes ends by the request's deadline, inside the lock and before
 * that limit, and one that cannot get it is answered with a page that says to try again. The web
 * server's limit is the frontend's own configuration here; that the site files say the same is the
 * server's test of the production files, which can read them wherever it runs.
 */
final class SessionLockTest extends TestCase
{
    public function test_the_lock_outlasts_the_web_servers_limit_and_the_wait_ends_before_it(): void
    {
        $limit = config('frontend.web_server_limit_seconds');
        $lock = config('session.block_lock_seconds');
        $wait = config('session.block_wait_seconds');
        $this->assertTrue(config('session.block'));
        $this->assertIsInt($limit);
        $this->assertIsInt($lock);
        $this->assertIsInt($wait);
        $this->assertGreaterThan($limit + intdiv($limit, 3), $lock, 'The lock never lapses while its request still runs: PHP-FPM looks for a request past its terminate time, the web server\'s limit, once in each third of it.');
        $this->assertLessThanOrEqual($lock, $wait);
        $this->assertLessThan($limit, $wait, 'A request that cannot get the lock is answered before the web server cuts it off.');
    }

    public function test_every_call_a_request_makes_ends_inside_the_lock_and_before_the_web_server_gives_up(): void
    {
        $limit = config('frontend.web_server_limit_seconds');
        $deadline = config('frontend.request_deadline_seconds');
        $tokenWait = config('frontend.token_address_wait_seconds');
        $writeWait = config('frontend.write_wait_seconds');
        $lock = config('session.block_lock_seconds');
        $this->assertIsInt($limit);
        $this->assertIsInt($deadline);
        $this->assertIsInt($tokenWait);
        $this->assertIsInt($writeWait);
        $this->assertIsInt($lock);
        $this->assertLessThan($limit, $deadline, 'The request\'s calls end before the web server gives up on it.');
        $this->assertLessThan($lock, $deadline, 'The lock outlasts the request\'s calls, which PHP would run past the web server\'s limit.');
        $this->assertLessThanOrEqual($deadline, $tokenWait, 'A renewal can be tried inside the deadline.');
        $this->assertLessThanOrEqual($deadline, $writeWait, 'A write can be made inside the deadline.');
        $this->assertSame($tokenWait, $writeWait, 'A write waits as long as a renewal, for the one reason: past the server\'s limit on a request.');
        $this->assertLessThanOrEqual($deadline, HttpApiTransport::TIMEOUT);
        $this->assertEqualsWithDelta((float) $deadline, $this->app->make(RequestDeadline::class)->secondsLeft(), 1.0, 'The deadline the calls keep to is this one.');
    }

    public function test_a_request_that_cannot_get_the_lock_is_told_to_try_again(): void
    {
        Route::middleware('web')->get('/aLockedPage', static function (): never {
            throw new LockTimeoutException;
        });

        $page = $this->get('/aLockedPage');

        $page->assertStatus(503)->assertHeader('Retry-After', '5')->assertSee('data-testid="busy"', false)->assertSee('try again');
        $page->assertDontSee('data-testid="errorPage"', false);
    }
}
