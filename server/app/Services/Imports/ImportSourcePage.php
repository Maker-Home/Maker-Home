<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\PluginFact;
use App\Contracts\Integrations\PluginPageSource;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Enums\Imports\ImportRunState;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\FactTone;
use App\Enums\Scheduling\Schedule;
use App\Http\Resources\Imports\ImportRunsSection;
use App\Http\Resources\Plugins\PluginSection;
use App\Jobs\Imports\MirrorImport;
use App\Services\Scheduling\ScheduledJobEvents;
use App\Services\Scheduling\ScheduledJobs;
use App\Support\Api\Caller;
use App\Support\Integrations\InstalledPlugin;
use Carbon\CarbonImmutable;
use Cron\CronExpression;
use Psr\Clock\ClockInterface;

/**
 * What the imports part adds to the page of each import source (docs/design.md MIG-3, MIG-6, R575): lines
 * that say how its last run ended and when, whether a run waits or runs now, how many records that run
 * left waiting for a person, and when the mirror is next due; and the section of its runs, which says
 * which of the import's acts the caller may take and how many records wait for a person. Shown to a
 * caller who may view imports. It reads the runs and the schedule and writes nothing.
 */
final readonly class ImportSourcePage implements PluginPageSource
{
    /**
     * @param  ImportRuns  $runs  The runs.
     * @param  ScheduledJobs  $scheduled  The jobs a person scheduled.
     * @param  ScheduledJobEvents  $events  The organization's time zone, which a daily job runs in.
     * @param  PermissionAnswer  $permissions  Which acts the caller may take.
     * @param  ClockInterface  $clock  The time now.
     */
    public function __construct(
        private ImportRuns $runs,
        private ScheduledJobs $scheduled,
        private ScheduledJobEvents $events,
        private PermissionAnswer $permissions,
        private ClockInterface $clock,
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
            default => new PluginFact('Last run', $last->dryRun ? 'Finished, as a trial that changed nothing' : 'Finished', $last->finishedAt, FactTone::Good),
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
     * When the mirror of the source is next due: the soonest of the jobs a person scheduled for it.
     *
     * @param  InstalledPlugin  $plugin  The import source.
     */
    private function nextRun(InstalledPlugin $plugin): PluginFact
    {
        $now = CarbonImmutable::instance($this->clock->now());
        $soonest = null;
        $dryRun = true;
        foreach ($this->scheduled->all() as $row) {
            if ($row->job !== MirrorImport::key() || ($row->parameters['pluginId'] ?? null) !== $plugin->id->value) {
                continue;
            }
            $due = $this->dueAfter($row->schedule, $row->run_at, $now);
            if ($due !== null && ($soonest === null || $due < $soonest)) {
                $soonest = $due;
                $dryRun = ($row->parameters['dryRun'] ?? true) !== false;
            }
        }

        return $soonest === null
            ? new PluginFact('Next run', 'Not on a schedule')
            : new PluginFact('Next run', $dryRun ? 'A trial run is due' : 'A run is due', $soonest);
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
