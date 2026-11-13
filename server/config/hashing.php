<?php

/*
 * Password hashing for the sign-in pages: Argon2id, PHP's own (docs/design.md OPS-18).
 */

declare(strict_types=1);

return [
    'driver' => 'argon2id',
    'bcrypt' => [
        'rounds' => 12,
        'verify' => true,
        'limit' => null,
    ],
    'argon' => [
        'memory' => 65536,
        'threads' => 1,
        'time' => 4,
        'verify' => true,
    ],
    'rehash_on_login' => true,
];
