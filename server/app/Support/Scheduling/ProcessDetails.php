<?php

declare(strict_types=1);

namespace App\Support\Scheduling;

/**
 * The process a run is recorded against: the host's name and the process id, as the scheduling part's
 * service provider reads them when the process starts.
 */
final readonly class ProcessDetails
{
    /**
     * @param  string  $host  The host's name, `unknown` when the platform cannot say.
     * @param  int  $processId  The process id, 0 when the platform cannot say.
     */
    public function __construct(
        public string $host,
        public int $processId,
    ) {}
}
