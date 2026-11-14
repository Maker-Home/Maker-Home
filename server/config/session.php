<?php

/*
 * The session of the server's sign-in pages (docs/design.md API-13, SEC-18): the database driver, a
 * cookie under the __Host- prefix, set Secure and HttpOnly with no Domain, its payload encrypted. The API
 * never reads a cookie. The test runs use the array driver (phpunit.xml). How long a browser's session
 * lives without a visit is the setting `signInPagesSessionSeconds`, never less than a sign-in session's
 * greatest age (R93): the sign-in pages' service provider sets `lifetime` from it when the session
 * manager is made. The value here, a year in minutes, is its start value.
 */

declare(strict_types=1);

return [
    'driver' => env('MH_SESSION_DRIVER', 'database'),
    'lifetime' => 525_600,
    'expire_on_close' => false,
    'encrypt' => true,
    'files' => storage_path('framework/sessions'),
    'connection' => null,
    'table' => 'sessions',
    'store' => null,
    'lottery' => [2, 100],
    'cookie' => '__Host-mhSignIn',
    'path' => '/',
    'domain' => null,
    'secure' => true,
    'http_only' => true,
    'same_site' => 'lax',
    'partitioned' => false,
];
