<?php

declare(strict_types=1);

namespace App\Support\Settings;

/**
 * One running process and the master key it encrypts under, as it last said (docs/design.md SEC-64).
 */
final readonly class ProcessMasterKey
{
    /**
     * @param  string  $process  Its machine's name and its kind.
     * @param  string  $kind  What it is: `worker` or `scheduler`.
     * @param  int  $masterVersion  The version of the master key it holds.
     * @param  \DateTimeImmutable  $seenAt  When it last said so.
     * @param  ?string  $connection  The queue connection a worker drains; null for the scheduler.
     */
    public function __construct(
        public string $process,
        public string $kind,
        public int $masterVersion,
        public \DateTimeImmutable $seenAt,
        public ?string $connection = null,
    ) {}
}
