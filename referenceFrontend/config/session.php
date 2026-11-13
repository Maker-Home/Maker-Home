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
 * (API-15). A request waits for the one before it at most thirty seconds, longer than any call to the
 * server may take.
 */

declare(strict_types=1);

$blockSeconds = 30;

return [
    'driver' => 'file',
    'lifetime' => 120,
    'expire_on_close' => false,
    'encrypt' => true,
    'files' => storage_path('framework/sessions'),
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
    'block_lock_seconds' => $blockSeconds,
    'block_wait_seconds' => $blockSeconds,
];
