<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Support\Database\RequestWaits;
use PHPUnit\Framework\TestCase;

/**
 * A web request's statements and lock waits end inside the web server's limit, where PHP-FPM would end
 * the request and log its query string (docs/design.md SEC-48, LOG-3); a process artisan runs keeps the
 * database's defaults.
 */
final class RequestWaitsTest extends TestCase
{
    /** The web server's limit on a request, in seconds (dev/phpFpm.conf, dev/site.conf). */
    private const int WEB_SERVER_LIMIT_SECONDS = 60;

    public function test_a_request_under_the_web_server_has_a_statement_and_a_lock_timeout_below_its_limit(): void
    {
        foreach (['fpm-fcgi', 'cli-server'] as $serverApi) {
            $options = RequestWaits::serverOptions($serverApi);

            $this->assertSame(['statement_timeout' => RequestWaits::STATEMENT_SECONDS.'s', 'lock_timeout' => RequestWaits::LOCK_SECONDS.'s'], $options);
        }
        $this->assertLessThan(self::WEB_SERVER_LIMIT_SECONDS, RequestWaits::STATEMENT_SECONDS);
        $this->assertLessThan(RequestWaits::STATEMENT_SECONDS, RequestWaits::LOCK_SECONDS);
    }

    public function test_a_process_artisan_runs_keeps_the_databases_defaults(): void
    {
        $this->assertSame([], RequestWaits::serverOptions('cli'));
    }

    public function test_the_connection_is_given_them_for_the_process_it_runs_in(): void
    {
        $config = require dirname(__DIR__, 3).'/config/database.php';

        $this->assertIsArray($config);
        $this->assertSame(RequestWaits::serverOptions(PHP_SAPI), $config['connections']['pgsql']['server_options'] ?? null);
    }
}
