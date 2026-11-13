<?php

/*
 * Laravel's cache. The frontend keeps nothing in it between requests: the default store is the
 * process's own memory, so nothing private is kept along the way (docs/design.md SEC-62).
 *
 * `sessionLocks` holds only the locks that answer one browser's requests one at a time
 * (config/session.php): files on the frontend's own storage, which every PHP worker shares. A lock file
 * holds the lock's random owner and nothing of the session.
 */

declare(strict_types=1);

return [
    'default' => 'array',
    'stores' => [
        'array' => [
            'driver' => 'array',
            'serialize' => false,
        ],
        'sessionLocks' => [
            'driver' => 'file',
            'path' => storage_path('framework/cache/sessionLocks'),
            'lock_path' => storage_path('framework/cache/sessionLocks'),
        ],
    ],
    'prefix' => 'mh-frontend-cache-',
];
