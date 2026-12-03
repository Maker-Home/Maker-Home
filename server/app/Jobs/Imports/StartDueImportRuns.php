<?php

declare(strict_types=1);

namespace App\Jobs\Imports;

use App\Contracts\ActorContext;
use App\Contracts\Scheduling\SchedulableJob;
use App\Contracts\SettingsReader;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CredentialType;
use App\Enums\Imports\ImportRunType;
use App\Services\Imports\ImportRuns;
use App\Support\Audit\Actor;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\ImportSettings;
use App\Support\Refusal;
use App\Support\Scheduling\JobArguments;
use App\Support\Scheduling\JobParameter;
use Carbon\CarbonImmutable;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Starts the import run that is due for each import source in use (docs/design.md MIG-6, OPS-12), while
 * the setting {@see ImportSettings::SCHEDULE_ENABLED} is on; off, it does nothing. A run is due where no
 * run of the source waits or runs, a mirror's run included, and the newest run of the source that wrote
 * what it read began at least {@see ImportSettings::INCREMENTAL_RUN_MINUTES} ago. The run due is a full run
 * where no full run that wrote what it read has finished, where the newest one began at least
 * {@see ImportSettings::FULL_RUN_DAYS} ago, or where its comparison counts invoices or payments still to bring, so the
 * first bring of an account drives itself to completion a full run at a time; an incremental run otherwise.
 *
 * Each run it starts writes what it reads and is handed to the long worker, as a run started by hand is,
 * with nobody as its starter. It is not a queued job: the tick runs it and it only writes rows, calling no
 * outside system, so it holds no claim; the run it starts is worked under the source's run lock. Safe to
 * run twice: a second start while a run waits or runs is refused, and logged. A refusal fails nothing,
 * since the tick is the system's: it is logged and the next source is tried. It takes no parameters, so a
 * person may also run it from a row of their own.
 */
final readonly class StartDueImportRuns implements SchedulableJob
{
    /**
     * The job's key.
     */
    #[\Override]
    public static function key(): string
    {
        return 'imports.startDueRuns';
    }

    /**
     * What it does.
     */
    #[\Override]
    public static function description(): string
    {
        return 'Starts the import run that is due for each import source: an incremental run every few minutes and a full run every few days, while the schedule is on.';
    }

    /**
     * It takes none.
     *
     * @return list<JobParameter>
     */
    #[\Override]
    public static function parameters(): array
    {
        return [];
    }

    /**
     * The job.
     *
     * @param  JobArguments  $arguments  None.
     */
    #[\Override]
    public static function fromArguments(JobArguments $arguments): self
    {
        return new self;
    }

    /**
     * Start the run due for each source.
     *
     * @param  ImportRuns  $runs  The runs and the sources.
     * @param  SettingsReader  $settings  Whether the schedule is on, and its two intervals.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     * @param  ActorContext  $actors  Who acts: a person's row sets them; the built-in schedule sets nobody, and the job
     *                                then acts as the system, with its key as the cause.
     */
    public function handle(ImportRuns $runs, SettingsReader $settings, ClockInterface $clock, LoggerInterface $log, ActorContext $actors): void
    {
        if (! $settings->boolean(ImportSettings::SCHEDULE_ENABLED)) {
            $log->debug('The import schedule is off: no run is started');

            return;
        }
        if ($actors->current() === null) {
            $actors->actingAs(new Actor(origin: ActorOrigin::Job, type: ActorType::System, credentialType: CredentialType::None, requestId: null, cause: self::key()), static function () use ($runs, $settings, $clock, $log): bool {
                self::startDue($runs, $settings, $clock, $log);

                return true;
            });

            return;
        }
        self::startDue($runs, $settings, $clock, $log);
    }

    /**
     * Start them, as whoever is acting.
     *
     * @param  ImportRuns  $runs  The runs and the sources.
     * @param  SettingsReader  $settings  The two intervals.
     * @param  ClockInterface  $clock  The time now.
     * @param  LoggerInterface  $log  The log.
     */
    private static function startDue(ImportRuns $runs, SettingsReader $settings, ClockInterface $clock, LoggerInterface $log): void
    {
        $now = CarbonImmutable::instance($clock->now());
        $minutes = $settings->integer(ImportSettings::INCREMENTAL_RUN_MINUTES);
        $days = $settings->integer(ImportSettings::FULL_RUN_DAYS);
        foreach ($runs->sources() as $plugin) {
            $pluginId = $plugin->recordId;
            if ($pluginId === null) {
                continue;
            }
            if ($runs->underWay($pluginId)) {
                $log->info('No import run was started: one of the source waits or runs', ['pluginId' => $plugin->id->value]);

                continue;
            }
            $newest = $runs->newestRealRun($pluginId);
            if ($newest !== null && self::began($newest) > $now->subMinutes($minutes)) {
                continue;
            }
            $full = $runs->newestFinishedFullRun($pluginId);
            $type = $full === null || self::began($full) <= $now->subDays($days) || $runs->leftToBring($full) ? ImportRunType::Full : ImportRunType::Incremental;
            $run = $runs->start($plugin, false, null, null, true, type: $type);
            if (! $run instanceof Refusal) {
                $log->info('An import run was started on the schedule', ['pluginId' => $plugin->id->value, 'importRunId' => $run->publicId->value, 'type' => $type->value]);
            } elseif ($run->code === RefusalCode::RunInProgress) {
                $log->info('No import run was started: another started first', ['pluginId' => $plugin->id->value]);
            } else {
                $log->warning('The schedule could not start an import run', ['pluginId' => $plugin->id->value, 'code' => $run->code->value]);
            }
        }
    }

    /**
     * When a run began: when it started running, or when it was started where it never ran.
     *
     * @param  ImportRunRecord  $run  The run.
     */
    private static function began(ImportRunRecord $run): \DateTimeImmutable
    {
        return $run->startedAt ?? $run->createdAt;
    }
}
