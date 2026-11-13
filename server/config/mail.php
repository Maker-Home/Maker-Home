<?php

/*
 * Laravel's mailer. Messages leave through a message transport provider, which builds its own mailer
 * from its own settings; this default sends nothing anywhere (array), so no environment can send real
 * mail by accident (docs/design.md OPS-6).
 */

declare(strict_types=1);

return [
    'default' => 'array',
    'mailers' => [
        'array' => [
            'transport' => 'array',
        ],
    ],
    'from' => [
        'address' => 'noreply@example.invalid',
        'name' => 'MakerHome',
    ],
    'markdown' => [
        'theme' => 'default',
        'paths' => [
            resource_path('views/vendor/mail'),
        ],
    ],
];
