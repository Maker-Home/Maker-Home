<?php

declare(strict_types=1);

namespace App\Support\Database;

/**
 * How long a request served by the web server may wait on the database (docs/design.md SEC-48, LOG-1,
 * LOG-3): a statement and a wait for a lock each end well inside the web server's limit of sixty seconds,
 * at which PHP itself would end the request.
 *
 * PHP's own time limit counts the script's work and not its waits, so a request held on a stalled
 * database runs on to the web server's limit, and PHP-FPM writes the request line it ends, query string
 * and all, to its log: for a link of the sign-in pages that is a secret that still works. Ended by the
 * database first, the request fails as any database failure does, through the project's own handling,
 * which never writes a query string, and the web server's limit is only a backstop. A process run by
 * artisan (the worker, the scheduler, a command, a migration and the tests) keeps the database's own
 * defaults: its work has limits of its own, and some of it runs long by design. Each process reads the
 * configuration for itself, which is never cached: a cached file, made by artisan, would carry artisan's
 * answer to every process.
 */
final class RequestWaits
{
    /** The longest one statement of a web request may run, in seconds. */
    public const int STATEMENT_SECONDS = 40;

    /** The longest a statement of a web request may wait for a lock, in seconds. */
    public const int LOCK_SECONDS = 30;

    /**
     * The connection's server settings for a process of a kind, as Laravel's PostgreSQL connector takes
     * them (`server_options`): none for a process artisan runs.
     *
     * @param  string  $serverApi  PHP's name for how the process runs, as `PHP_SAPI` gives it.
     * @return array<string, string>
     */
    public static function serverOptions(string $serverApi): array
    {
        if ($serverApi === 'cli' || $serverApi === 'phpdbg') {
            return [];
        }

        return ['statement_timeout' => self::STATEMENT_SECONDS.'s', 'lock_timeout' => self::LOCK_SECONDS.'s'];
    }
}
