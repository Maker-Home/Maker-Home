<?php

/*
 * Laravel's authentication wiring, which belongs to the sign-in part (docs/design.md SSO-13, SSO-14,
 * D167). There is no User model: what both guards sign in is a sign-in session, never a person, so a
 * token's subject is the session's id and the person is read through it (R54).
 *
 * `signIn` is Laravel's session guard, for the server's sign-in pages and the authorization address.
 * `api` is Passport's token guard, which the caller identifier asks about a bearer token. Both read the
 * one user provider over the sign-in sessions, which finds only a session that is live: not ended, not idle
 * past its limit, not past its greatest age, its person neither suspended nor merged away.
 */

declare(strict_types=1);

return [
    'defaults' => [
        'guard' => 'api',
        'passwords' => null,
    ],
    'guards' => [
        'signIn' => [
            'driver' => 'session',
            'provider' => 'signInSessions',
        ],
        'api' => [
            'driver' => 'passport',
            'provider' => 'signInSessions',
        ],
    ],
    'providers' => [
        'signInSessions' => [
            'driver' => 'signInSessions',
        ],
    ],
    'passwords' => [],
    'password_timeout' => 10800,
];
