<?php

declare(strict_types=1);

namespace Tests\Feature;

use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

/**
 * The lock on a browser's session (docs/design.md SEC-21, R128; config/session.php): it outlasts the
 * longest a request may run, a request waits for it no longer than it lasts and less than the web
 * server's limit, and one that cannot get it is answered with a page that says to try again.
 */
final class SessionLockTest extends TestCase
{
    public function test_the_lock_outlasts_the_web_servers_limit_and_the_wait_ends_before_it(): void
    {
        $limits = [];
        foreach (['dev/site.conf', 'production/site.conf.template'] as $file) {
            $text = (string) file_get_contents(dirname(base_path()).'/'.$file);
            preg_match('/^fastcgi_read_timeout (\d+)s;$/m', $text, $found);
            $limits[] = (int) ($found[1] ?? self::fail($file.' names the web server\'s limit.'));
        }
        $limit = max($limits);
        $lock = config('session.block_lock_seconds');
        $wait = config('session.block_wait_seconds');
        $this->assertTrue(config('session.block'));
        $this->assertIsInt($lock);
        $this->assertIsInt($wait);
        $this->assertGreaterThan($limit, $lock, 'The lock never lapses while its request still runs.');
        $this->assertLessThanOrEqual($lock, $wait);
        $this->assertLessThan($limit, $wait, 'A request that cannot get the lock is answered before the web server cuts it off.');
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
