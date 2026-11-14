<?php

declare(strict_types=1);

namespace App\Jobs\Reports;

use App\Contracts\SettingsReader;
use App\Services\Reports\ReportExports;
use App\Services\Reports\ReportRuns;
use App\Support\Reports\ReportsSettings;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Purges kept results by age (docs/design.md REP-8): every run asked for longer ago than the setting's
 * hours, and the file of every download made that long ago, whose export is kept as the record that the
 * rows left.
 */
final readonly class PurgeReportRuns
{
    /**
     * Purge.
     *
     * @param  ReportRuns  $runs  The kept runs.
     * @param  ReportExports  $exports  The downloads' files.
     * @param  SettingsReader  $settings  How long they are kept.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    public function handle(ReportRuns $runs, ReportExports $exports, SettingsReader $settings, ClockInterface $clock, LoggerInterface $log): void
    {
        $before = CarbonImmutable::instance($clock->now())->subHours(max(1, $settings->integer(ReportsSettings::RUN_KEEP_HOURS)))->toDateTimeImmutable();
        $removedRuns = $runs->purge($before);
        $removedFiles = $exports->removeFilesBefore($before);
        $log->info('Report runs purged', ['removedRuns' => $removedRuns, 'removedFiles' => $removedFiles]);
    }
}
