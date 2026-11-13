<?php

/*
 * Blade, for every page of the frontend. Compiled templates go to the process's own storage folder.
 */

declare(strict_types=1);

return [
    'paths' => [
        resource_path('views'),
    ],
    'compiled' => storage_path('framework/views'),
];
