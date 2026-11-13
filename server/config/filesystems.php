<?php

/*
 * Laravel's disks. Only the local disk, inside the process's storage folder (LARAVEL_STORAGE_PATH, on a
 * volume of each service's own). Files that the system keeps for people go through a storage provider,
 * never through a disk named here.
 */

declare(strict_types=1);

return [
    'default' => 'local',
    'disks' => [
        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => false,
            'throw' => true,
            'report' => false,
        ],
    ],
    'links' => [],
];
