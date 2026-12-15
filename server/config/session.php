<?php

/*
 * The session of the server's sign-in pages (docs/design.md API-13, SEC-18): the database driver, a
 * cookie under the __Host- prefix, set Secure and HttpOnly with no Domain, its payload encrypted. The API
 * never reads a cookie. The test runs use the array driver (phpunit.xml). How long a browser's session
 * lives without a visit is the setting `signInPagesSessionSeconds`, never less than a sign-in session's
 * greatest age (R93): the sign-in pages' service provider sets `lifetime` from it when the session
 * manager is made. The value here, a year in minutes, is its start value.
 *
 * The requests of one browser are answered one at a time (R128): each request that runs on the session,
 * every sign-in page and the authorization address, holds a lock on the session's id in the default
 * cache store, which every server process shares, from before the session is read until after it is
 * written. So what the pages keep in the session for one use (a reauthentication for a change, a set-up waiting,
 * new recovery codes, a passkey's challenge, a sign-in in progress) is used once, however many presses
 * arrive together. The lock outlasts the longest a request may run, so a request is never answered
 * while the one before it still runs: PHP-FPM ends a request at its terminate time (dev/phpFpm.conf,
 * the web server's limit of sixty seconds), but looks for one past it only once in each third of that
 * time, so a request can run for four thirds of it; the lock lasts that and a margin. A request waits
 * for it no longer than the lock lasts, and is then told to try again
 * (App\Http\Middleware\SignInPages\RespondAsPage).
 */

declare(strict_types=1);

$terminateSeconds = 60;
$longestRequestSeconds = $terminateSeconds + intdiv($terminateSeconds, 3);

return [
    'driver' => env('MH_SESSION_DRIVER', 'database'),
    'lifetime' => 525_600,
    'expire_on_close' => false,
    'encrypt' => true,
    'files' => storage_path('framework/sessions'),
    'connection' => null,
    'table' => 'laravel_sessions',
    'store' => null,
    'lottery' => [2, 100],
    'cookie' => '__Host-mhSignIn',
    'path' => '/',
    'domain' => null,
    'secure' => true,
    'http_only' => true,
    'same_site' => 'lax',
    'partitioned' => false,
    'block' => true,
    'block_store' => null,
    'block_lock_seconds' => $longestRequestSeconds + 10,
    'block_wait_seconds' => 20,
];
