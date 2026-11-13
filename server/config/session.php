<?php

/*
 * The session of the server's sign-in pages (docs/design.md API-13, SEC-18): the database driver, a
 * cookie under the __Host- prefix, set Secure and HttpOnly with no Domain, its payload encrypted. The API
 * never reads a cookie. The test runs use the array driver (phpunit.xml).
 */

declare(strict_types=1);

return [
    'driver' => env('MH_SESSION_DRIVER', 'database'),
    'lifetime' => 120,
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
