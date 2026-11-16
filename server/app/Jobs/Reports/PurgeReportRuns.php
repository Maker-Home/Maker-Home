<?php

declare(strict_types=1);

namespace App\Jobs\Reports;

use App\Contracts\ActorContext;
use App\Contracts\SettingsReader;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Services\Reports\ReportExports;
use App\Services\Reports\ReportRuns;
use App\Support\Audit\Actor;
use App\Support\Reports\ReportsSettings;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Collects what no longer stands (docs/design.md REP-8): every kept run that {@see ReportRuns} says no
 * longer stands, which was already not found, and the file of every download made longer ago than the
 * setting's hours, whose export is kept as the record that the rows left. It decides nothing of its own.
 * Removing a file's record goes through the audit path, so the job acts as the system, with its key as
 * the cause; the scheduler runs it in the tick, with nobody acting.
 */
final readonly class PurgeReportRuns
{
    /** What the run is recorded as caused by, on the trail of the files it removes. */
    public const string CAUSE = 'reports.purgeReportRuns';

    /**
     * Purge.
     *
     * @param  ReportRuns  $runs  The kept runs.
     * @param  ReportExports  $exports  The downloads' files.
     * @param  SettingsReader  $settings  How long a download's file is kept.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: the job acts as the system, with its key as the cause.
     */
    public function handle(ReportRuns $runs, ReportExports $exports, SettingsReader $settings, ClockInterface $clock, LoggerInterface $log, ActorContext $actors): void
    {
        $before = CarbonImmutable::instance($clock->now())->subHours(max(1, $settings->integer(ReportsSettings::RUN_KEEP_HOURS)))->toDateTimeImmutable();
        [$removedRuns, $removedFiles] = $actors->actingAs(
            new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::CAUSE),
            static fn (): array => [$runs->purge(), $exports->removeFilesBefore($before)],
        );
        $log->info('Report runs purged', ['removedRuns' => $removedRuns, 'removedFiles' => $removedFiles]);
    }
}
