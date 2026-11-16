<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Contracts\SettingsReader;
use App\Enums\Integrations\BackupType;
use App\Support\Backups\BackupSettings;
use App\Support\Backups\BackupState;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;

/**
 * Says what state the backups are in (docs/design.md OPS-36), the one place it is worked out: for the
 * API, the command line and the watch alike. A backup is stale when there is no good one, or the last
 * good one finished longer ago than the setting allows. Beside it is the last backup of the stored files
 * that holds every file whole, which a backup of the database that succeeded need not have beside it.
 */
final readonly class BackupStatus
{
    /**
     * @param  BackupRuns  $runs  The record of runs.
     * @param  SettingsReader  $settings  When a backup is stale.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private BackupRuns $runs,
        private SettingsReader $settings,
        private ClockInterface $clock,
    ) {}

    /**
     * The state now.
     */
    public function now(): BackupState
    {
        $hours = max(1, $this->settings->integer(BackupSettings::STALE_AFTER_HOURS));
        $lastGood = $this->runs->lastGood(BackupType::Database);
        $oldestFresh = CarbonImmutable::instance($this->clock->now())->subHours($hours);

        return new BackupState(
            $lastGood,
            $this->runs->lastRestoreTest(),
            $lastGood === null || CarbonImmutable::instance($lastGood->finishedAt)->lessThan($oldestFresh),
            $hours,
            $this->runs->lastGood(BackupType::StoredFiles),
        );
    }
}
