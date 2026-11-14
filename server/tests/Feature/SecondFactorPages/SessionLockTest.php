<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Providers\SecondFactorPagesServiceProvider;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;

/**
 * One browser's requests are answered one at a time (docs/design.md R128): every request on the pages'
 * session holds a lock on its id for longer than the web server lets a request run, and waits for the
 * one before it no longer than that lock. A request that cannot take the lock in its time is told to try
 * again, and nothing is checked or counted for it.
 */
final class SessionLockTest extends SecondFactorPagesTestCase
{
    /** The web server's limit on one request, in seconds (dev/site.conf, production/site.conf.template). */
    private const int WEB_SERVER_LIMIT_SECONDS = 60;

    public function test_the_pages_session_blocks_for_longer_than_a_request_may_run_and_waits_no_longer_than_its_lock(): void
    {
        $config = $this->app->make('config');
        $lock = $config->get('session.block_lock_seconds');
        $wait = $config->get('session.block_wait_seconds');

        $this->assertTrue($config->get('session.block'));
        $this->assertIsInt($lock);
        $this->assertIsInt($wait);
        $this->assertGreaterThan(self::WEB_SERVER_LIMIT_SECONDS, $lock, 'A lock never lapses while the request holding it may still run.');
        $this->assertLessThanOrEqual($lock, $wait);
        foreach (['dev/site.conf', 'production/site.conf.template'] as $site) {
            $this->assertStringContainsString('fastcgi_read_timeout '.self::WEB_SERVER_LIMIT_SECONDS.'s;', (string) file_get_contents(dirname(base_path()).'/'.$site));
        }
    }

    public function test_a_request_that_cannot_take_the_browsers_lock_is_told_to_try_again_and_its_answer_is_not_checked(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithPassword($this->addressOf($made['person']));
        $this->app->make('config')->set('session.block_wait_seconds', 0);
        $locks = $this->app->make(CacheFactory::class)->store()->getStore();
        $this->assertInstanceOf(LockProvider::class, $locks);
        $held = $locks->lock('session:'.$this->cookie, 70);
        $this->assertTrue($held->get());

        $busy = $this->browse('POST', '/signIn/secondFactor/code', ['code' => $this->nextCode($made['secret'])]);

        $busy->assertStatus(SecondFactorPagesServiceProvider::BUSY_STATUS)->assertSee('still being answered');
        $this->assertSame([], $this->sessionsOf($made['person']), 'Nothing was checked: nobody is signed in.');
        $this->assertSame([], $this->log->messages('error'), 'It is no failure.');
        $held->release();
        $signedIn = $this->browse('POST', '/signIn/secondFactor/code', ['code' => $this->nextCode($made['secret'])]);
        $this->assertSame('/signIn/security', $this->pathOf($signedIn), 'Once the lock is free the same browser goes on, its answer not counted before.');
    }
}
