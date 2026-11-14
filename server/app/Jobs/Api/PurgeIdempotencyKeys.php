<?php

declare(strict_types=1);

namespace App\Jobs\Api;

use App\Services\Api\IdempotencyKeyStore;
use Psr\Log\LoggerInterface;

/**
 * Removes the kept first answers to idempotency keys that no repeat is answered from any more, those kept
 * `idempotencyKeyHours` ago or longer (docs/design.md API-4, SEC-64): an answer can carry a secret shown
 * once, and one kept past its use would be one more value every replacement of the master key must read.
 * The API layer's service provider schedules it daily; it carries no data, so a run is the same whenever
 * it comes. It is not a queued job: the scheduler runs it in the tick, so the run row the tick writes is
 * the purge's own.
 */
final readonly class PurgeIdempotencyKeys
{
    /**
     * Purge.
     *
     * @param  IdempotencyKeyStore  $answers  The kept answers.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(IdempotencyKeyStore $answers, LoggerInterface $log): void
    {
        $log->info('Kept idempotent answers purged', ['removed' => $answers->purge()]);
    }
}
