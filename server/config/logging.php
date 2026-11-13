<?php

/*
 * Where the log goes is one setting, decided by the environment (docs/design.md LOG-7):
 * MH_LOG_WRITE is stdout, file (the path in MH_LOG_FILE) or syslog, the default when nothing is set.
 * MH_LOG_LEVEL is the lowest level written, debug when nothing is set. Any other value stops the process
 * at start, rather than logging somewhere nobody looks.
 *
 * Every line carries what Laravel's Context holds (App\Enums\LogContextKey): the request id, the actor,
 * where the request came from, the job or hook. The stored log and the alert are further channels,
 * added beside this one and never in its place.
 */

declare(strict_types=1);

use Monolog\Handler\NullHandler;
use Monolog\Handler\StreamHandler;

$destination = env('MH_LOG_WRITE', 'syslog');
$level = env('MH_LOG_LEVEL', 'debug');
if (! in_array($destination, ['stdout', 'file', 'syslog'], true)) {
    throw new InvalidArgumentException('MH_LOG_WRITE is stdout, file or syslog.');
}
if (! in_array($level, ['debug', 'info', 'notice', 'warning', 'error', 'critical', 'alert', 'emergency'], true)) {
    throw new InvalidArgumentException('MH_LOG_LEVEL is a log level, such as debug or info.');
}
$file = env('MH_LOG_FILE');
if ($destination === 'file' && (! is_string($file) || $file === '')) {
    throw new InvalidArgumentException('MH_LOG_WRITE=file needs the path in MH_LOG_FILE.');
}

return [
    'default' => $destination,
    'deprecations' => [
        'channel' => 'null',
        'trace' => false,
    ],
    'channels' => [
        'stdout' => [
            'driver' => 'monolog',
            'level' => $level,
            'handler' => StreamHandler::class,
            'handler_with' => [
                'stream' => 'php://stdout',
            ],
            'replace_placeholders' => true,
        ],
        'file' => [
            'driver' => 'single',
            'path' => $file,
            'level' => $level,
            'replace_placeholders' => true,
        ],
        'syslog' => [
            'driver' => 'syslog',
            'level' => $level,
            'facility' => LOG_USER,
            'ident' => 'makerhome',
            'replace_placeholders' => true,
        ],
        'null' => [
            'driver' => 'monolog',
            'handler' => NullHandler::class,
        ],
        // Where Laravel writes when the configured channel itself fails.
        'emergency' => [
            'path' => 'php://stderr',
        ],
    ],
];
