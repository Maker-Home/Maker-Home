<?php

declare(strict_types=1);

namespace App\Jobs\Imports;

use App\Contracts\SettingsReader;
use App\Services\Imports\ImportRuns;
use App\Support\Imports\ImportSettings;
use Psr\Log\LoggerInterface;

/**
 * Removes the import runs that ended longer ago than the setting keeps them, with what each could not
 * place and its comparison (docs/design.md MIG-3, R88, AUD-1); each source's latest finished run stays,
 * whatever its age, and a run in progress is never touched. The imports part's service provider schedules
 * it daily; it carries no data, so a run is the same whenever it comes. It is not a queued job: the
 * scheduler runs it in the tick, so the run row the tick writes is the purge's own.
 */
final readonly class PurgeImportRuns
{
    /**
     * Purge.
     *
     * @param  ImportRuns  $runs  The runs.
     * @param  SettingsReader  $settings  How many days a run is kept.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(ImportRuns $runs, SettingsReader $settings, LoggerInterface $log): void
    {
        $keepDays = $settings->integer(ImportSettings::KEEP_DAYS);
        $removed = $runs->purge($keepDays);
        $log->info('Import runs purged', ['removed' => $removed, 'keepDays' => $keepDays]);
    }
}
