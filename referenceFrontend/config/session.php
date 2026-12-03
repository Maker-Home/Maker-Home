<?php

/*
 * The frontend's session store (docs/design.md SEC-18, SEC-19, API-16): Laravel's file session on the
 * frontend's own storage volume, its payload encrypted with the frontend's own key (config/app.php). It
 * holds a signed-in person's token and renewal value, which never reach the browser. The browser holds
 * only the cookie that names the entry: under the __Host- prefix, so Secure, path / and no Domain, and
 * HttpOnly. Its SameSite rule is not the protection against forged requests; the forgery check is
 * (App\Http\Middleware\PreventForgery).
 *
 * The requests of one browser are answered one at a time: each holds a lock on its session id, in the
 * `sessionLocks` store shared by every PHP worker (config/cache.php), from before the session is read
 * until after it is written. So a token renewed by one request is the token the next one reads, and a
 * renewal value is never sent twice, which the server would take as a replay and end the whole sign-in
 * (API-15). The lock lasts longer than the longest a request may run, so it never lapses while its
 * request still runs: PHP-FPM ends a request at its terminate time, the web server's limit
 * (config/frontend.php, dev/phpFpm.conf), but looks for one past it only once in each third of that
 * time, so a request can run for four thirds of it; the lock lasts that and a margin. The request's own
 * deadline, under that limit, ends every call it makes to the server, and PHP's work after the last call
 * is short. A request waits for the one before it no longer than the lock
 * lasts, and less than the web server's limit, so a request that cannot get the lock in that time is
 * answered with the page that says to try again (resources/views/errors/busy.blade.php) and not cut off.
 * A configuration test holds the three to that.
 *
 * The session lasts a year without use, which is where the server's idle limit for a sign-in session
 * starts (docs/design.md SEC-21, D247), so the frontend never ends a sign-in before the server does.
 * Where an admin sets the server's limit longer, a page read after the year is finished silently on the
 * sign-in the server still holds (App\Http\Middleware\RequireSignIn); where shorter, the renewal is
 * refused and the person signs in again. Its cookie lasts as long, and Laravel sweeps the files of
 * sessions older than it.
 */

declare(strict_types=1);

/** The longest a request to the frontend may run, the web server's limit, in seconds (config/frontend.php). */
$requestLimitSeconds = (require __DIR__.'/frontend.php')['web_server_limit_seconds'];

/** How long a session lasts without use, in minutes: a year. */
$lifetimeMinutes = 365 * 24 * 60;

return [
    'driver' => 'file',
    'lifetime' => $lifetimeMinutes,
    'expire_on_close' => false,
    'encrypt' => true,
    'files' => storage_path('framework/sessions'),
    // The fields of a form kept while its reauthentication waits, each with a life of its own (App\Services\Admin\KeptFields).
    'kept_forms' => storage_path('framework/keptForms'),
    // The calls a development site keeps for the development bar to open, each with a life of its own, in the same manner (App\Services\Api\KeptApiCalls).
    'kept_api_calls' => storage_path('framework/keptApiCalls'),
    'connection' => null,
    'table' => null,
    'store' => null,
    'lottery' => [2, 100],
    'cookie' => '__Host-mhSession',
    'path' => '/',
    'domain' => null,
    'secure' => true,
    'http_only' => true,
    'same_site' => 'lax',
    'partitioned' => false,
    'block' => true,
    'block_store' => 'sessionLocks',
    'block_lock_seconds' => $requestLimitSeconds + intdiv($requestLimitSeconds, 3) + 10,
    'block_wait_seconds' => $requestLimitSeconds - 10,
];
