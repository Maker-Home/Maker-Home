<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Services\Queues\Facts\SystemFaults;
use App\Support\Backups\BackupState;
use Illuminate\Contracts\Cache\Repository as Cache;
use Psr\Log\LoggerInterface;

/**
 * The watch on stale backups (docs/design.md OPS-36; docs/codingStandards.md, Watchdogs alert and
 * reclaim): when there is no good backup, or the last good one is older than the setting allows, it is
 * reported, and nothing more. The watch never makes a backup itself.
 *
 * The report is one log line at error, which is a row of the stored log (LOG-4). The system faults queue
 * (QUE-3) holds the newest such line for as long as {@see BackupStatus} says the backup is stale, and not
 * for the hours a logged error stays, so the line says what it reports. Each stale backup is reported once: the watch
 * remembers it in Laravel's cache by the last good backup's row, so the next tick says nothing more, and
 * a backup that goes stale again after a newer good one is a new report. A failed backup is reported by
 * the run itself.
 */
final readonly class BackupWatch
{
    /** How long a report is remembered, in seconds: thirty days. */
    private const int REMEMBERED_SECONDS = 2592000;

    /**
     * @param  BackupStatus  $status  Whether the backup is stale.
     * @param  Cache  $cache  Remembers what was reported.
     * @param  LoggerInterface  $log  Where a report goes.
     */
    public function __construct(
        private BackupStatus $status,
        private Cache $cache,
        private LoggerInterface $log,
    ) {}

    /**
     * Report a stale backup that has not been reported.
     *
     * @return bool Whether one was reported now.
     */
    public function check(): bool
    {
        $state = $this->status->now();
        if (! $state->stale) {
            return false;
        }
        if (! $this->cache->add('backups.stale:'.($state->lastGoodBackup->id ?? 'none'), true, self::REMEMBERED_SECONDS)) {
            return false;
        }
        $this->log->error($state->lastGoodBackup === null ? 'There is no good backup of the database' : 'The last good backup is older than the setting allows', $this->context($state));

        return true;
    }

    /**
     * What the report says beside its message.
     *
     * @param  BackupState  $state  The state.
     * @return array<string, string|int|null>
     */
    private function context(BackupState $state): array
    {
        return [
            'lastGoodBackupAt' => $state->lastGoodBackup?->finishedAt->format('Y-m-d\TH:i:s\Z'),
            'staleAfterHours' => $state->staleAfterHours,
            SystemFaults::SHOWN_AS => SystemFaults::SHOWN_AS_STALE_BACKUP,
        ];
    }
}
