<?php

/*
 * Laravel's authentication wiring. The guards are the sign-in part's: the API's guard returns the caller
 * (a person and token, a key, both, or nobody), and the sign-in pages use Laravel's session guard. They
 * are added here by that part. There is no User model: a person is the people part's record.
 */

declare(strict_types=1);

return [
    'defaults' => [
        'guard' => 'api',
        'passwords' => null,
    ],
    'guards' => [],
    'providers' => [],
    'passwords' => [],
    'password_timeout' => 10800,
];
