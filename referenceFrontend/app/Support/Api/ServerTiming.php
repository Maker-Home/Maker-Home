<?php

declare(strict_types=1);

namespace App\Support\Api;

/**
 * What the server says of its own time on one answer, read from the answer's `Server-Timing` header
 * (https://www.w3.org/TR/server-timing/), as the server writes it: `boot` and `app`, its time before and
 * inside the API's steps; `db`, the time of the statements it ran, with their count as `"<n> statements"`;
 * and `mem`, which the bar does not show. Any other metric is passed over.
 */
final readonly class ServerTiming
{
    /** The header the server's numbers come in. */
    public const string HEADER = 'Server-Timing';

    /**
     * @param  float  $bootMilliseconds  The server's time before its API's steps began.
     * @param  float  $appMilliseconds  The server's time inside its API's steps.
     * @param  float  $databaseMilliseconds  The time of the statements the server ran.
     * @param  int  $statements  How many statements the server ran.
     */
    public function __construct(
        public float $bootMilliseconds,
        public float $appMilliseconds,
        public float $databaseMilliseconds,
        public int $statements,
    ) {}

    /**
     * Read the header.
     *
     * @param  string  $header  The header's value; empty where the answer carried none.
     * @return ?self Null where the header lacks the boot, the work or the database's metric.
     */
    public static function read(string $header): ?self
    {
        $metrics = [];
        foreach (explode(',', $header) as $metric) {
            $parts = array_map(trim(...), explode(';', $metric));
            $name = array_shift($parts);
            $parameters = [];
            foreach ($parts as $part) {
                [$key, $value] = array_pad(explode('=', $part, 2), 2, '');
                $parameters[strtolower(trim($key))] = trim(trim($value), '"');
            }
            $metrics[$name] = $parameters;
        }
        $boot = $metrics['boot']['dur'] ?? null;
        $app = $metrics['app']['dur'] ?? null;
        $database = $metrics['db']['dur'] ?? null;
        if (! is_numeric($boot) || ! is_numeric($app) || ! is_numeric($database)
            || preg_match('/^(\d+) statements?$/', $metrics['db']['desc'] ?? '', $count) !== 1) {
            return null;
        }

        return new self((float) $boot, (float) $app, (float) $database, (int) $count[1]);
    }
}
