<?php

declare(strict_types=1);

namespace Tests\Feature\SecondFactorPages;

use App\Http\Middleware\LimitRequestTime;
use App\Providers\SecondFactorPagesServiceProvider;
use App\Support\Settings\SettingChecks;
use Illuminate\Contracts\Cache\Factory as CacheFactory;
use Illuminate\Contracts\Cache\LockProvider;

/**
 * One browser's requests are answered one at a time (docs/design.md R128): every request on the pages'
 * session holds a lock on its id for longer than PHP-FPM lets a request run, which is its terminate time
 * and the third of it between two of its looks for a request past that time, and waits for the one
 * before it no longer than that lock. A request that cannot take the lock in its time is told to try
 * again, and nothing is checked or counted for it.
 */
final class SessionLockTest extends SecondFactorPagesTestCase
{
    /** The web server's limit on one request, in seconds (dev/site.conf, production/site.conf.template). */
    private const int WEB_SERVER_LIMIT_SECONDS = 60;

    public function test_the_pages_session_blocks_for_longer_than_php_fpm_lets_a_request_run_and_waits_no_longer_than_its_lock(): void
    {
        $config = $this->app->make('config');
        $lock = $config->get('session.block_lock_seconds');
        $wait = $config->get('session.block_wait_seconds');
        $terminate = self::terminateSeconds();

        $this->assertTrue($config->get('session.block'));
        $this->assertIsInt($lock);
        $this->assertIsInt($wait);
        $this->assertGreaterThan($terminate + intdiv($terminate, 3), $lock, 'A lock never lapses while the request holding it may still run: FPM looks for a request past its terminate time once in each third of it.');
        $this->assertLessThanOrEqual($lock, $wait);
        foreach (['dev/site.conf', 'production/site.conf.template'] as $site) {
            $this->assertStringContainsString('fastcgi_read_timeout '.self::WEB_SERVER_LIMIT_SECONDS.'s;', (string) file_get_contents(dirname(base_path()).'/'.$site));
        }
    }

    public function test_php_stops_a_request_at_the_web_servers_limit_and_the_request_time_limit_stays_below_it(): void
    {
        $checks = $this->app->make(SettingChecks::class);

        $this->assertSame(self::WEB_SERVER_LIMIT_SECONDS, self::terminateSeconds(), 'PHP itself ends a request that runs past the web server\'s limit, waiting on the database included.');
        $this->assertLessThan(self::WEB_SERVER_LIMIT_SECONDS, LimitRequestTime::GREATEST_SECONDS);
        $this->assertNull($checks->problem(LimitRequestTime::SETTING, LimitRequestTime::GREATEST_SECONDS));
        $this->assertNotNull($checks->problem(LimitRequestTime::SETTING, LimitRequestTime::GREATEST_SECONDS + 1), 'A request time limit past its greatest is refused.');
    }

    public function test_every_php_service_runs_with_the_pool_file_the_locks_are_reckoned_from(): void
    {
        $image = (string) file_get_contents(dirname(base_path()).'/dev/Dockerfile');
        $this->assertSame(1, preg_match('/^FROM \S+ AS base$(.*?)^FROM /ms', $image, $base), 'The image has a base stage, which every PHP service runs.');

        $this->assertMatchesRegularExpression('#^COPY phpFpm\.conf /usr/local/etc/php-fpm\.d/zz-makerhome\.conf$#m', $base[1] ?? '', 'The base stage copies the pool file, so its terminate time is the one every PHP service keeps.');
    }

    public function test_at_the_authorization_address_a_request_that_waited_out_the_lock_is_told_to_try_again(): void
    {
        $made = $this->withAuthenticator();
        $this->signInWithCode($made);
        $client = $this->callers->client();
        $authorize = '/oauth/authorize?'.http_build_query([
            'response_type' => 'code',
            'client_id' => $client['client']->public_id,
            'redirect_uri' => $client['returnAddress'],
            'code_challenge' => rtrim(strtr(base64_encode(hash('sha256', str_repeat('v', 64), true)), '+/', '-_'), '='),
            'code_challenge_method' => 'S256',
            'state' => 'state-of-the-sample-client',
            'scope' => 'everything',
        ]);
        $this->app->make('config')->set('session.block_wait_seconds', 0);
        $locks = $this->app->make(CacheFactory::class)->store()->getStore();
        $this->assertInstanceOf(LockProvider::class, $locks);
        $held = $locks->lock('session:'.$this->cookie, 70);
        $this->assertTrue($held->get());

        $busy = $this->browse('GET', $authorize);
        $held->release();

        $busy->assertStatus(SecondFactorPagesServiceProvider::BUSY_STATUS)->assertSee('still being answered');
        $this->assertStringNotContainsString('server_error', (string) $busy->getContent());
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

    /**
     * PHP-FPM's terminate time, in seconds, as the pool file every PHP service runs with sets it.
     */
    private static function terminateSeconds(): int
    {
        $pool = (string) file_get_contents(dirname(base_path()).'/dev/phpFpm.conf');
        self::assertSame(1, preg_match('/^request_terminate_timeout = ([0-9]+)s$/m', $pool, $terminate), 'The pool file sets a terminate time.');

        return (int) ($terminate[1] ?? 0);
    }
}
