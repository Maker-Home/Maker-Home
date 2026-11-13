<?php

declare(strict_types=1);

namespace App\Jobs\System;

use App\Contracts\SettingsReader;
use App\Services\System\StoredLog;
use App\Support\System\SystemSettings;
use Psr\Log\LoggerInterface;

/**
 * Removes the stored log lines older than the setting keeps them (docs/design.md LOG-6). The system
 * part's service provider schedules it daily; it carries no data, so a run is the same whenever it
 * comes. It is not a queued job: the scheduler runs it in the tick, so the run row the tick writes is
 * the purge's own, with its real end and its error.
 */
final readonly class PurgeLogEntries
{
    /**
     * Purge.
     *
     * @param  StoredLog  $log  The stored log.
     * @param  SettingsReader  $settings  How many days lines are kept.
     * @param  LoggerInterface  $logger  The log.
     */
    public function handle(StoredLog $log, SettingsReader $settings, LoggerInterface $logger): void
    {
        $keepDays = $settings->integer(SystemSettings::STORED_LOG_KEEP_DAYS);
        $removed = $log->purge($keepDays);
        $logger->info('Stored log purged', ['removed' => $removed, 'keepDays' => $keepDays]);
    }
}
