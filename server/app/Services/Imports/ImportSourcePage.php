<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Integrations\PluginPageSource;
use App\Contracts\PermissionAnswer;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\Permission;
use App\Enums\Imports\ImportRunState;
use App\Enums\Imports\ImportRunType;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\FactTone;
use App\Enums\Scheduling\Schedule;
use App\Http\Resources\Imports\ImportRunsSection;
use App\Http\Resources\Plugins\PluginSection;
use App\Jobs\Imports\MirrorImport;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Services\Scheduling\ScheduledJobs;
use App\Support\Api\Caller;
use App\Support\Imports\ImportSettings;
use App\Support\Integrations\InstalledPlugin;
use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Psr\Clock\ClockInterface;

/**
 * What the imports part adds to the page of each import source (docs/design.md MIG-3, MIG-6, R575): lines
 * that say how its last run ended, of which type, and when, whether a run waits or runs now, how many
 * records that run left waiting for a person, and which run is due next and when; and the section of its
 * runs, which says which of the import's acts the caller may take and how many records wait for a person.
 * Shown to a caller who may view imports. It reads the runs, the settings and the schedule and writes
 * nothing: the next run is worked out each time it is read (P6).
 */
final readonly class ImportSourcePage implements PluginPageSource
{
    /**
     * @param  ImportRuns  $runs  The runs.
     * @param  ScheduledJobs  $scheduled  The jobs a person scheduled.
     * @param  ScheduledJobEvents  $events  The organization's time zone, which a daily job runs in.
     * @param  PermissionAnswer  $permissions  Which acts the caller may take.
     * @param  ClockInterface  $clock  The time now.
     * @param  SettingsReader  $settings  Whether the import's own schedule is on, and its two intervals.
     */
    public function __construct(
        private ImportRuns $runs,
        private ScheduledJobs $scheduled,
        private ScheduledJobEvents $events,
        private PermissionAnswer $permissions,
        private ClockInterface $clock,
        private SettingsReader $settings,
    ) {}

    /**
     * An import source's.
     */
    #[\Override]
    public function capability(): Capability
    {
        return Capability::ImportSourceInterface;
    }

    /**
     * The permission to view imports.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::SystemImportRunView];
    }

    /**
     * The lines about the source's runs.
     *
     * @param  InstalledPlugin  $plugin  The import source.
     * @return list<PluginFact>
     */
    #[\Override]
    public function facts(InstalledPlugin $plugin): array
    {
        $current = $plugin->recordId === null ? null : $this->runs->currentRun($plugin->recordId);
        // A whole run nobody works any more reads as the failed run it is, before the next start records it so.
        $stopped = $current !== null && $current->state === ImportRunState::Failed && $current->personId === null ? $current : null;
        $last = $stopped ?? ($plugin->recordId === null ? null : $this->runs->latestEnded($plugin->recordId));
        $finished = $last?->state === ImportRunState::Finished ? $last : ($plugin->recordId === null ? null : $this->runs->latestEnded($plugin->recordId, true));
        $facts = [match (true) {
            $last === null => new PluginFact('Last run', 'None yet'),
            $last->state === ImportRunState::Failed => new PluginFact('Last run', 'Failed', $last->finishedAt, FactTone::Fault),
            default => new PluginFact('Last run', ($last->incremental() ? 'Finished, an incremental run' : 'Finished, a full run').($last->dryRun ? ', as a trial that changed nothing' : ''), $last->finishedAt, FactTone::Good),
        }];
        $facts[] = $current !== null && $current->state !== ImportRunState::Failed
            ? new PluginFact('Now', 'A run is waiting or running')
            : new PluginFact('Now', 'No run is waiting or running');
        if ($finished !== null) {
            $waiting = $this->runs->waitingForAPerson($finished);
            $facts[] = $waiting === 0
                ? new PluginFact('Waiting for a person', 'None')
                : new PluginFact('Waiting for a person', $waiting === 1 ? '1 record' : "{$waiting} records", null, FactTone::Warning);
        }
        $facts[] = $this->nextRun($plugin);

        return $facts;
    }

    /**
     * The section of its runs, with the acts the caller may take.
     *
     * @param  InstalledPlugin  $plugin  The import source.
     * @param  Caller  $caller  Who is calling.
     */
    #[\Override]
    public function section(InstalledPlugin $plugin, Caller $caller): PluginSection
    {
        $finished = $plugin->recordId === null ? null : $this->runs->latestEnded($plugin->recordId, true);

        return PluginSection::ofImportRuns(new ImportRunsSection(
            $plugin->id,
            $this->permissions->forOperation($caller, Permission::SystemImportRunCreate) === true,
            $this->permissions->forOperation($caller, Permission::SystemImportLinkCreate) === true,
            $this->permissions->forOperation($caller, Permission::SystemImportLinkDelete) === true,
            $this->permissions->forOperation($caller, Permission::SystemImportRunSettleGoneRecord) === true,
            $this->permissions->forOperation($caller, Permission::MembersImportRefreshCreate) === true,
            $finished === null ? 0 : $this->runs->waitingForAPerson($finished),
        ));
    }

    /**
     * Which run of the source is due next and when: the sooner of the run the import's own schedule starts
     * next, where it is on, and the soonest mirror a person scheduled for the source (MIG-6).
     *
     * @param  InstalledPlugin  $plugin  The import source.
     */
    private function nextRun(InstalledPlugin $plugin): PluginFact
    {
        $now = CarbonImmutable::instance($this->clock->now());
        $soonest = null;
        $words = 'Not on a schedule';
        foreach ($this->scheduled->all() as $row) {
            if ($row->job !== MirrorImport::key() || ($row->parameters['pluginId'] ?? null) !== $plugin->id->value) {
                continue;
            }
            $due = $this->dueAfter($row->schedule, $row->run_at, $now);
            if ($due !== null && ($soonest === null || $due < $soonest)) {
                $soonest = $due;
                $words = ($row->parameters['dryRun'] ?? true) !== false ? 'A full dry run a person scheduled is due' : 'A full run a person scheduled is due';
            }
        }
        $own = $plugin->recordId === null ? null : $this->dueOnSchedule($plugin->recordId, $now);
        if ($own !== null && ($soonest === null || $own[0] < $soonest)) {
            [$soonest, $type] = $own;
            $words = $type === ImportRunType::Full ? 'A full run is due' : 'An incremental run is due';
        }

        return new PluginFact('Next run', $words, $soonest);
    }

    /**
     * When the import's own schedule starts the next run of a source, and of which type, where the schedule
     * is on; null where it is off. With the newest run that wrote what it read beginning the wait of the
     * minutes, and the newest finished full run the wait of the days, the next run is due once the minutes
     * have passed, and is a full run where the days have passed by then, an incremental run otherwise; a
     * full run whose comparison counts invoices or payments still to bring is due as soon as the minutes allow. A
     * moment passed reads as now.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  CarbonImmutable  $now  The time now.
     * @return ?array{0: \DateTimeImmutable, 1: ImportRunType}
     */
    private function dueOnSchedule(int $pluginId, CarbonImmutable $now): ?array
    {
        if (! $this->settings->boolean(ImportSettings::SCHEDULE_ENABLED)) {
            return null;
        }
        $newest = $this->runs->newestRealRun($pluginId);
        $full = $this->runs->newestFinishedFullRun($pluginId);
        $next = $newest === null ? $now : CarbonImmutable::instance($newest->startedAt ?? $newest->createdAt)->addMinutes($this->settings->integer(ImportSettings::INCREMENTAL_RUN_MINUTES));
        $fullAt = $full === null || $this->runs->leftToBring($full) ? $now : CarbonImmutable::instance($full->startedAt ?? $full->createdAt)->addDays($this->settings->integer(ImportSettings::FULL_RUN_DAYS));
        $at = $next < $now ? $now : $next;

        return [$at->toDateTimeImmutable(), $fullAt <= $at ? ImportRunType::Full : ImportRunType::Incremental];
    }

    /**
     * The next moment a schedule fires after now; null for a one-off whose time has passed.
     *
     * @param  Schedule  $schedule  The schedule.
     * @param  ?CarbonImmutable  $runAt  When a one-off runs.
     * @param  CarbonImmutable  $now  The time now.
     */
    private function dueAfter(Schedule $schedule, ?CarbonImmutable $runAt, CarbonImmutable $now): ?\DateTimeImmutable
    {
        if ($schedule === Schedule::Once) {
            return $runAt !== null && $runAt > $now ? $runAt->toDateTimeImmutable() : null;
        }
        $zone = $schedule->inOrganizationTime() ? $this->events->organizationTimeZone() : 'UTC';

        return \DateTimeImmutable::createFromInterface((new CronExpression($schedule->expression()))->getNextRunDate($now->toDateTimeImmutable(), 0, false, $zone));
    }
}
