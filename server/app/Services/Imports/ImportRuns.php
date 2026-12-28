<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\ImportRecordLinks;
use App\Contracts\NamedLock;
use App\Contracts\People\PersonRepository;
use App\Contracts\SettingsReader;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Imports\ImportRunState;
use App\Enums\Imports\ImportRunType;
use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\Capability;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PluginReferenceType;
use App\Enums\Integrations\PluginState;
use App\Enums\WorkingTable;
use App\Http\Resources\Imports\ImportComparisonRow;
use App\Http\Resources\Reference;
use App\Jobs\Imports\RunImport;
use App\Models\Imports\ImportLink;
use App\Models\IntegrationKeys\IntegrationKey;
use App\Models\Integrations\PluginRecord;
use App\Models\People\Person;
use App\Services\Audit\WorkingStore;
use App\Services\IntegrationKeys\IntegrationKeyService;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\Integrations\PluginCellReferences;
use App\Services\Integrations\PluginRegistry;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Imports\ImportComparisonLine;
use App\Support\Imports\ImportRunFilter;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\ImportRunView;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\ImportTally;
use App\Support\Imports\UnplacedEntry;
use App\Support\Integrations\InstalledPlugin;
use App\Support\Integrations\IntegrationSettings;
use App\Support\PublicId;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * The one place an import run is started, moved through its states, given its results, found, listed and purged (MIG-3, MIG-6, MIG-29).
 *
 * A run, what it could not place and its comparison are working state in `import_runs`,
 * `import_unplaced_records` and `import_comparison_rows`, written through the working store and nowhere
 * else. One run of a source at a time: a start takes the source's start lock for its transaction and is
 * refused with `runInProgress` while another run of the source waits or runs, and a partial unique index
 * holds the same rule in the database. A started run is either pushed to the job queue in the transaction
 * that writes it, or written as running for a starter that holds the run lock and works it at once, so no
 * run is left waiting with nothing to work it; one left running, or waiting past its time limit, while
 * nobody holds the run lock is failed by the next start and never worked again. An incremental run reads
 * changes since a moment its start works out and writes, and is refused with `fullRunNeeded` while no full
 * run of the source that wrote what it read has finished.
 */
final readonly class ImportRuns
{
    /** The front of the name of the lock a start takes for its transaction. */
    public const string START_LOCK = 'imports.start.';

    /** The front of the name of the lock a run holds while it works. */
    public const string RUN_LOCK = 'imports.run.';

    /** How long a start waits for another start of the same source. */
    public const float START_LOCK_WAIT_SECONDS = 10.0;

    /** Why a run left running is failed. */
    public const string STOPPED = 'Its worker stopped before it ended.';

    /** Why a run left waiting is failed. */
    public const string NEVER_WORKED = 'No worker took it within its time limit.';

    /** How a moment is given to the database. */
    private const string MOMENT_FORMAT = 'Y-m-d H:i:s.uP';

    /** How many lines are written in one statement. */
    private const int CHUNK = 500;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction of each write. Its default connection is asked at each call.
     * @param  WorkingStore  $store  Writes and reads the three tables.
     * @param  NamedLock  $locks  The start lock and the run lock.
     * @param  Dispatcher  $jobs  Pushes a run to the job queue.
     * @param  PluginRegistry  $registry  The import sources.
     * @param  CursorPager  $pager  Pages the lists.
     * @param  PublicIdGenerator  $ids  Makes each run's id.
     * @param  SettingsReader  $settings  A run's time limit.
     * @param  ClockInterface  $clock  When a run starts and ends.
     * @param  PersonRepository  $people  The person kept for one who started a run and was merged since.
     * @param  ImportLinkColumns  $columns  Whether a link's end can be read yet.
     * @param  KeyColumns  $keyColumns  Whether a run keeps the integration key that started it yet.
     * @param  IntegrationKeyService  $keys  The public id of the integration key that started a run.
     * @param  PluginCellReferences  $references  The names here of the records a run's lines are about.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private WorkingStore $store,
        private NamedLock $locks,
        private Dispatcher $jobs,
        private PluginRegistry $registry,
        private CursorPager $pager,
        private PublicIdGenerator $ids,
        private SettingsReader $settings,
        private ClockInterface $clock,
        private PersonRepository $people,
        private ImportLinkColumns $columns,
        private KeyColumns $keyColumns,
        private IntegrationKeyService $keys,
        private PluginCellReferences $references,
    ) {}

    /**
     * Whether a run keeps the integration key that started it, which is whether the migration that adds its
     * column has run; while it has not, a key is refused the start of a run.
     */
    public function keepsKey(): bool
    {
        return $this->keyColumns->isThere('import_runs.started_by_integration_key_id');
    }

    /**
     * Start a run: written as waiting and pushed to the job queue, or, for a starter that holds the run
     * lock of the source and works the run at once, written as running.
     *
     * @param  InstalledPlugin  $plugin  The import source, handed and of the capability.
     * @param  bool  $dryRun  Whether it writes nothing.
     * @param  ?Person  $person  The one person it brings up to date; null for a whole run.
     * @param  ?PublicId  $startedBy  Who started it; null for a run on a schedule.
     * @param  bool  $queued  Whether it goes to the job queue; false when its starter, holding the run
     *                        lock, works it now.
     * @param  ?IntegrationKey  $startedByKey  The integration key that started it, where a key called alone;
     *                                         null otherwise. A caller asks first that the table keeps it
     *                                         ({@see keepsKey()}).
     * @param  ImportRunType  $type  A full run unless told otherwise; a refresh of one person is always a full
     *                               run. An incremental run reads changes since the start of the newest
     *                               finished run of the source that wrote what it read, of either type, less
     *                               {@see ImportEngine::CHANGED_SINCE_MARGIN}.
     * @return ImportRunRecord|Refusal A refusal with code `runInProgress` while another run or start of the
     *                                 source is in progress, `fullRunNeeded` for an incremental run while no
     *                                 full run of the source that wrote what it read has finished, or
     *                                 `unknownReference` for a plugin that is not an import source in use.
     *
     * @throws \LogicException When a key starts it before the table keeps the key.
     */
    public function start(InstalledPlugin $plugin, bool $dryRun, ?Person $person, ?PublicId $startedBy, bool $queued = true, ?IntegrationKey $startedByKey = null, ImportRunType $type = ImportRunType::Full): ImportRunRecord|Refusal
    {
        $type = $person === null ? $type : ImportRunType::Full;
        $pluginId = $plugin->recordId;
        if ($pluginId === null || $plugin->manifest->capability !== Capability::ImportSourceInterface || $plugin->state !== PluginState::InUse || $plugin->unfit !== null) {
            return self::notASource();
        }

        return $this->connections->connection()->transaction(function () use ($plugin, $pluginId, $dryRun, $person, $startedBy, $queued, $startedByKey, $type): ImportRunRecord|Refusal {
            if (! $this->locks->acquireForTransaction(self::START_LOCK.$pluginId, self::START_LOCK_WAIT_SECONDS)) {
                return self::inProgress($plugin);
            }
            $this->failStale($pluginId);
            if ($this->rows()->where('plugin_id', $pluginId)->whereIn('state', [ImportRunState::Waiting->value, ImportRunState::Running->value])->exists()) {
                return self::inProgress($plugin);
            }
            $changedSince = null;
            if ($type === ImportRunType::Incremental) {
                if ($this->newestFinishedFullRun($pluginId) === null) {
                    return self::fullRunNeeded($plugin);
                }
                $newest = $this->rows()->where('plugin_id', $pluginId)->where('state', ImportRunState::Finished->value)->whereNull('person_id')->where('dry_run', false)->orderByDesc('id')->first(['started_at']);
                /** @var ?object{started_at: ?string} $newest */
                $changedSince = $newest === null || $newest->started_at === null ? null : CarbonImmutable::parse($newest->started_at)->utc()->modify(ImportEngine::CHANGED_SINCE_MARGIN)->format(self::MOMENT_FORMAT);
                if ($changedSince === null) {
                    return self::fullRunNeeded($plugin);
                }
            }
            $publicId = $this->ids->next();
            $now = $this->moment();
            $row = [
                'public_id' => $publicId->value,
                'plugin_id' => $pluginId,
                'person_id' => $person?->id,
                'started_by_person' => $startedBy?->value,
                'dry_run' => $dryRun,
                'type' => $type->value,
                'changed_since' => $changedSince,
                'state' => ($queued ? ImportRunState::Waiting : ImportRunState::Running)->value,
                'made_count' => 0,
                'changed_count' => 0,
                'unchanged_count' => 0,
                'unplaced_count' => 0,
                'refused_count' => 0,
                'possible_duplicate_count' => 0,
                'failure' => null,
                'started_at' => $queued ? null : $now,
                'finished_at' => null,
                'created_at' => $now,
                'updated_at' => $now,
            ];
            if ($this->keepsKey()) {
                $row['started_by_integration_key_id'] = $startedByKey?->id;
            } elseif ($startedByKey !== null) {
                throw new \LogicException('A key\'s run is refused until import_runs.started_by_integration_key_id is there.');
            }
            $this->store->write(WorkingTable::ImportRuns, static fn (Builder $runs): bool => $runs->insert($row));
            if ($queued) {
                $this->jobs->dispatch(new RunImport($publicId->value, $this->runSeconds()));
            }

            return $this->find($publicId->value) ?? throw new \LogicException('A run just written is gone.');
        });
    }

    /**
     * Whether a run of a source is waiting or running: while one is, the source is still at work and is
     * not switched off (INT-15). A run nobody works is failed first ({@see failStale()}), so only one a
     * worker holds, or one still waiting within its time limit, keeps the source at work.
     *
     * @param  int  $pluginId  The source's row key.
     */
    public function underWay(int $pluginId): bool
    {
        $this->failStale($pluginId);

        return $this->rows()->where('plugin_id', $pluginId)->whereIn('state', [ImportRunState::Waiting->value, ImportRunState::Running->value])->exists();
    }

    /**
     * Fail every run of a source that nobody works: one left running, or left waiting past its time limit,
     * while nobody holds the source's run lock, which this connection proves by taking it. A starter that
     * works its run at once holds the lock already and is working no run yet, so it may fail them too.
     *
     * @param  int  $pluginId  The source's plugin record.
     */
    public function failStale(int $pluginId): void
    {
        $waitedSince = $this->waitedSince()->format(self::MOMENT_FORMAT);
        $stale = fn (Builder $runs): Builder => $runs->where('plugin_id', $pluginId)->where(static fn (Builder $either): Builder => $either
            ->where('state', ImportRunState::Running->value)
            ->orWhere(static fn (Builder $waiting): Builder => $waiting->where('state', ImportRunState::Waiting->value)->where('created_at', '<', $waitedSince)));
        if (! $stale($this->rows())->exists() || ! $this->locks->acquireForSession(self::RUN_LOCK.$pluginId, 0.0)) {
            return;
        }
        try {
            $now = $this->moment();
            foreach ([ImportRunState::Running->value => self::STOPPED, ImportRunState::Waiting->value => self::NEVER_WORKED] as $state => $why) {
                $this->store->write(WorkingTable::ImportRuns, static fn (Builder $runs): int => $stale($runs)->where('state', $state)->update([
                    'state' => ImportRunState::Failed->value,
                    'failure' => $why,
                    'finished_at' => $now,
                    'updated_at' => $now,
                ]));
            }
        } finally {
            $this->locks->releaseForSession(self::RUN_LOCK.$pluginId);
        }
    }

    /**
     * A run as it stands now, derived and never written (MIG-29): one that waits or runs and that
     * {@see failStale()} would fail, because nobody holds its source's run lock and it is left running or
     * has waited past its time limit, reads as failed, with the words failStale() writes, so whoever
     * asked for it does not see it under way after its worker is gone. Any other run reads as stored.
     *
     * @param  ImportRunRecord  $run  The run as stored.
     */
    public function asNow(ImportRunRecord $run): ImportRunRecord
    {
        $why = match ($run->state) {
            ImportRunState::Running => self::STOPPED,
            ImportRunState::Waiting => $run->createdAt < $this->waitedSince() ? self::NEVER_WORKED : null,
            default => null,
        };
        if ($why === null || ! $this->locks->acquireForSession(self::RUN_LOCK.$run->pluginId, 0.0)) {
            return $run;
        }
        $this->locks->releaseForSession(self::RUN_LOCK.$run->pluginId);

        return new ImportRunRecord(
            $run->id,
            $run->publicId,
            $run->pluginId,
            $run->personId,
            $run->startedByPerson,
            $run->dryRun,
            ImportRunState::Failed,
            $run->madeCount,
            $run->changedCount,
            $run->unchangedCount,
            $run->unplacedCount,
            $run->refusedCount,
            $run->possibleDuplicateCount,
            $why,
            $run->createdAt,
            $run->startedAt,
            $run->finishedAt,
            $run->startedByIntegrationKey,
            $run->type,
            $run->changedSince,
        );
    }

    /**
     * The moment before which a run still waiting has waited past its time limit.
     */
    private function waitedSince(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now())->utc()->subSeconds($this->runSeconds());
    }

    /**
     * Move a waiting run to running, once.
     *
     * @param  ImportRunRecord  $run  The run.
     * @return ?ImportRunRecord The run, running; null when another took it or it ended.
     */
    public function markRunning(ImportRunRecord $run): ?ImportRunRecord
    {
        $now = $this->moment();
        $moved = $this->store->write(WorkingTable::ImportRuns, static fn (Builder $runs): int => $runs->where('id', $run->id)
            ->where('state', ImportRunState::Waiting->value)
            ->update(['state' => ImportRunState::Running->value, 'started_at' => $now, 'updated_at' => $now]));

        return $moved === 1 ? $this->find($run->publicId->value) : null;
    }

    /**
     * End a run with what it did: its counts, what it could not place, its comparison, and why it failed
     * where it did.
     *
     * @param  ImportRunRecord  $run  The run, running.
     * @param  ImportTally  $tally  What it did.
     * @param  list<array{measure: string, source: int, here: int}>  $comparison  Its comparison, in order.
     * @param  ?string  $failure  Why it failed, for an admin, naming no person; null when it finished.
     */
    public function finish(ImportRunRecord $run, ImportTally $tally, array $comparison, ?string $failure): ImportRunRecord
    {
        return $this->connections->connection()->transaction(function () use ($run, $tally, $comparison, $failure): ImportRunRecord {
            $now = $this->moment();
            // A dry run's people and records were undone with its work, so a line names only a person or a record that is stored.
            $named = array_values(array_unique(array_filter(array_map(static fn (array $one): ?int => $one['personId'], $tally->unplacedRecords()), static fn (?int $id): bool => $id !== null)));
            $stored = array_fill_keys(Person::query()->whereKey($named)->pluck('id')->all(), true);
            $records = [];
            foreach ($tally->unplacedRecords() as $one) {
                if ($one['recordType'] !== null && $one['recordId'] !== null) {
                    $records[$one['recordType']->value][$one['recordId']] = $one['recordId'];
                }
            }
            $storedRecords = [];
            foreach ($records as $type => $keys) {
                $model = PluginReferenceType::from($type)->model();
                $storedRecords[$type] = array_fill_keys(array_map(static fn (mixed $key): int => is_numeric($key) ? (int) $key : 0, $model::query()->whereKey(array_values($keys))->pluck('id')->all()), true);
            }
            $unplaced = array_map(static fn (array $one): array => [
                'import_run_id' => $run->id,
                'type' => $one['type'],
                'source_reference' => $one['reference'],
                'reason' => $one['reason'],
                'not_placed' => $one['notPlaced'],
                'linkable' => $one['linkable'],
                'person_id' => $one['personId'] !== null && isset($stored[$one['personId']]) ? $one['personId'] : null,
                'name' => $one['name'],
                'at' => $one['at'] === null ? null : CarbonImmutable::instance($one['at'])->utc()->format(self::MOMENT_FORMAT),
                'record_type' => self::storedType($one, $stored, $storedRecords),
                'record_id' => $one['recordType'] !== null && $one['recordId'] !== null && isset($storedRecords[$one['recordType']->value][$one['recordId']]) ? $one['recordId'] : null,
                'step' => $one['step'],
                'step_at' => $one['stepAt']?->value,
                'differences' => $one['differences'] === [] ? null : json_encode($one['differences'], JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                'created_at' => $now,
                'updated_at' => $now,
            ], $tally->unplacedRecords());
            foreach (array_chunk($unplaced, self::CHUNK) as $chunk) {
                $this->store->write(WorkingTable::ImportUnplacedRecords, static fn (Builder $rows): bool => $rows->insert($chunk));
            }
            $lines = [];
            foreach ($comparison as $position => $line) {
                $lines[] = [
                    'import_run_id' => $run->id,
                    'position' => $position,
                    'measure' => $line['measure'],
                    'source_figure' => $line['source'],
                    'here_figure' => $line['here'],
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
            foreach (array_chunk($lines, self::CHUNK) as $chunk) {
                $this->store->write(WorkingTable::ImportComparisonRows, static fn (Builder $rows): bool => $rows->insert($chunk));
            }
            $this->store->write(WorkingTable::ImportRuns, static fn (Builder $runs): int => $runs->where('id', $run->id)->update([
                'state' => ($failure === null ? ImportRunState::Finished : ImportRunState::Failed)->value,
                'made_count' => $tally->counted(ImportOutcome::Made),
                'changed_count' => $tally->counted(ImportOutcome::Changed),
                'unchanged_count' => $tally->counted(ImportOutcome::Unchanged),
                'unplaced_count' => $tally->counted(ImportOutcome::Unplaced),
                'refused_count' => $tally->counted(ImportOutcome::Refused),
                'possible_duplicate_count' => $tally->possibleDuplicates,
                'failure' => $failure,
                'finished_at' => $now,
                'updated_at' => $now,
            ]));

            return $this->find($run->publicId->value) ?? throw new \LogicException('A run just ended is gone.');
        });
    }

    /**
     * The type of the record here a line names as it is stored: none where that record, or the person a line about a
     * person names, is not stored, since a dry run undid it.
     *
     * @param  array{personId: ?int, recordType: ?PluginReferenceType, recordId: ?int}  $line  The line as the tally keeps it.
     * @param  array<int, true>  $people  The people named who are stored, by row key.
     * @param  array<string, array<int, true>>  $records  The records named that are stored, by type, then row key.
     */
    private static function storedType(array $line, array $people, array $records): ?string
    {
        $type = $line['recordType'];
        if ($type === PluginReferenceType::Person) {
            return $line['personId'] !== null && isset($people[$line['personId']]) ? $type->value : null;
        }

        return $type !== null && $line['recordId'] !== null && isset($records[$type->value][$line['recordId']]) ? $type->value : null;
    }

    /**
     * Move the runs that brought one person up to date, and the lines of the lists that name one person,
     * to another, for a merge.
     *
     * @param  int  $from  The row key of the person merged.
     * @param  int  $to  The row key of the person kept.
     */
    public function movePerson(int $from, int $to): void
    {
        $now = $this->moment();
        $this->store->write(WorkingTable::ImportRuns, static fn (Builder $runs): int => $runs->where('person_id', $from)->update(['person_id' => $to, 'updated_at' => $now]));
        $this->store->write(WorkingTable::ImportUnplacedRecords, static fn (Builder $lines): int => $lines->where('person_id', $from)->update(['person_id' => $to, 'updated_at' => $now]));
    }

    /**
     * Remove every run that ended more than some days ago, with its lists, but each source's latest
     * finished run, which stays whatever its age. A run that waits or runs is never removed.
     *
     * @param  int  $keepDays  How many days a run is kept; at least one.
     * @return int How many runs were removed.
     */
    public function purge(int $keepDays): int
    {
        $before = CarbonImmutable::instance($this->clock->now())->utc()->subDays(max(1, $keepDays))->format(self::MOMENT_FORMAT);
        $latest = $this->rows()->selectRaw('max(id)')->where('state', ImportRunState::Finished->value)->groupBy('plugin_id');
        $ids = $this->rows()->select('id')
            ->whereIn('state', [ImportRunState::Finished->value, ImportRunState::Failed->value])
            ->where('finished_at', '<', $before)
            ->whereNotIn('id', $latest)
            ->pluck('id')->map(static fn (mixed $id): int => (int) $id)->all();
        $removed = 0;
        foreach (array_chunk($ids, self::CHUNK) as $chunk) {
            $removed += $this->connections->connection()->transaction(function () use ($chunk): int {
                $this->store->write(WorkingTable::ImportUnplacedRecords, static fn (Builder $rows): int => $rows->whereIn('import_run_id', $chunk)->delete());
                $this->store->write(WorkingTable::ImportComparisonRows, static fn (Builder $rows): int => $rows->whereIn('import_run_id', $chunk)->delete());

                return $this->store->write(WorkingTable::ImportRuns, static fn (Builder $runs): int => $runs->whereIn('id', $chunk)->delete());
            });
        }

        return $removed;
    }

    /**
     * A run by its public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?ImportRunRecord
    {
        $row = $this->rows()->where('public_id', $publicId)->first();

        return $row === null ? null : self::record($row);
    }

    /**
     * The seconds one run may take on a worker, from the setting held inside its bounds.
     */
    public function runSeconds(): int
    {
        return ImportSettings::runSeconds($this->settings->integer(ImportSettings::RUN_SECONDS));
    }

    /**
     * The most seconds one call to a plugin may take, from the setting the plugins' guard holds each call
     * to: what a run keeps back from its time limit for the call it is about to make.
     */
    public function callSeconds(): int
    {
        return max(1, $this->settings->integer(IntegrationSettings::CALL_SECONDS));
    }

    /**
     * The import source a run reads, as installed now; null when it is not installed any more.
     *
     * @param  ImportRunRecord  $run  The run.
     */
    public function pluginOf(ImportRunRecord $run): ?InstalledPlugin
    {
        foreach ($this->registry->installed() as $plugin) {
            if ($plugin->recordId === $run->pluginId) {
                return $plugin;
            }
        }

        return null;
    }

    /**
     * The import sources in use, in name order.
     *
     * @return list<InstalledPlugin>
     */
    public function sources(): array
    {
        return $this->registry->ofCapability(Capability::ImportSourceInterface);
    }

    /**
     * The person a refresh brings up to date, or null for a whole run.
     *
     * @param  ImportRunRecord  $run  The run.
     */
    public function personOf(ImportRunRecord $run): ?Person
    {
        return $run->personId === null ? null : Person::query()->whereKey($run->personId)->first();
    }

    /**
     * One page of the runs, the newest first.
     *
     * @param  ImportRunFilter  $filter  Which runs.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<ImportRunView>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(ImportRunFilter $filter, PageRequest $page): Page|Refusal
    {
        $found = $this->pager->page($this->listQuery($filter), $page);
        if ($found instanceof Refusal) {
            return $found;
        }
        /** @var list<object> $rows */
        $rows = $found->items;

        return $found->withItems($this->views(array_map(self::record(...), $rows)));
    }

    /**
     * Where a run stands in the list of runs as the same filters keep it, read from the same query as a page of
     * it ({@see self::page()}): the runs on either side of it, its place and the total. A run the filters do not
     * keep keeps its place by its row key and is answered as not in the list.
     *
     * @param  ImportRunRecord  $run  The run.
     * @param  ImportRunFilter  $filter  Which runs.
     * @return Neighbors<ImportRunRecord>
     *
     * @throws \LogicException When a stored id is not a public id.
     */
    public function neighbors(ImportRunRecord $run, ImportRunFilter $filter): Neighbors
    {
        $placed = new \stdClass;
        $placed->id = $run->id;

        return $this->pager->neighbors($this->listQuery($filter), $placed)->map(static fn (mixed $row): ImportRunRecord => self::record((object) $row));
    }

    /**
     * The query of every run a list's filters keep, the newest first: the list pages it, and a run's place is
     * read from it.
     *
     * @param  ImportRunFilter  $filter  Which runs.
     */
    private function listQuery(ImportRunFilter $filter): Builder
    {
        $query = $this->rows()->orderByDesc('id');
        if ($filter->pluginId !== null) {
            $query->whereIn('plugin_id', PluginRecord::query()->select('id')->where('public_id', $filter->pluginId)->toBase());
        }
        if ($filter->state !== null) {
            $query->where('state', $filter->state->value);
        }
        if ($filter->type !== null) {
            $query->where('type', $filter->type->value);
        }

        return $query;
    }

    /**
     * One page of what a run could not place, with the differences it listed, in the order it was met:
     * each with the person here it names, and whether it is a person's record not placed that an admin
     * has since linked by hand, which is derived when it is read.
     *
     * @param  ImportRunRecord  $run  The run.
     * @param  PageRequest  $page  The page asked for.
     * @param  ?ImportRecordLinks  $links  The run's source, guarded, where it is on and gives the address of a
     *                                     record; null where it gives none.
     * @return Page<UnplacedEntry>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function unplacedPage(ImportRunRecord $run, PageRequest $page, ?ImportRecordLinks $links = null): Page|Refusal
    {
        $query = $this->store->table(WorkingTable::ImportUnplacedRecords)->where('import_run_id', $run->id)->orderBy('id');
        $found = $this->pager->page($query, $page);
        if ($found instanceof Refusal) {
            return $found;
        }
        /** @var list<object{type: string, source_reference: string, reason: string, not_placed: bool, linkable: ?bool, person_id: int|string|null, name?: ?string, at?: ?string, record_type?: ?string, record_id?: int|string|null, step?: ?string, step_at?: ?string, differences?: ?string}> $rows */
        $rows = $found->items;

        return $found->withItems($this->entriesOf($run, $rows, $links));
    }

    /**
     * How many of the records a run could not place still wait for a person (MIG-3): a person it could
     * not place that nobody has linked since. Worked out as it is read, as the run's page shows them.
     *
     * @param  ImportRunRecord  $run  The run.
     */
    public function waitingForAPerson(ImportRunRecord $run): int
    {
        $waiting = 0;
        $this->store->table(WorkingTable::ImportUnplacedRecords)->where('import_run_id', $run->id)->orderBy('id')
            ->chunk(self::CHUNK, function (iterable $rows) use ($run, &$waiting): void {
                /** @var list<object{type: string, source_reference: string, reason: string, not_placed: bool, linkable: ?bool, person_id: int|string|null, name?: ?string, at?: ?string, record_type?: ?string, record_id?: int|string|null, step?: ?string, step_at?: ?string, differences?: ?string}> $listed */
                $listed = [...$rows];
                foreach ($this->entriesOf($run, $listed, null) as $entry) {
                    $waiting += $entry->linkable ? 1 : 0;
                }
            });

        return $waiting;
    }

    /**
     * The newest run of the whole source that has ended, finished or failed, or only finished when asked,
     * refreshes of one person left out; null while none has.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  bool  $finishedOnly  Whether a failed run is passed over.
     */
    public function latestEnded(int $pluginId, bool $finishedOnly = false): ?ImportRunRecord
    {
        $states = $finishedOnly ? [ImportRunState::Finished->value] : [ImportRunState::Finished->value, ImportRunState::Failed->value];
        $row = $this->rows()->where('plugin_id', $pluginId)->whereNull('person_id')->whereIn('state', $states)->orderByDesc('id')->first();

        return $row === null ? null : self::record($row);
    }

    /**
     * Every run stored as waiting or running, of every source, the oldest first, as stored: nothing is
     * read as failed, and nothing is written.
     *
     * @return list<ImportRunRecord>
     */
    public function waitingOrRunning(): array
    {
        $rows = $this->rows()->whereIn('state', [ImportRunState::Waiting->value, ImportRunState::Running->value])->orderBy('id')->get();

        return array_values(array_map(self::record(...), $rows->all()));
    }

    /**
     * The run of a source that waits or runs as stored, as it reads now ({@see asNow()}): one nobody works
     * reads as failed. Unlike {@see underWay()} it fails no run and writes nothing. Null where none is
     * stored as waiting or running.
     *
     * @param  int  $pluginId  The source's plugin record.
     */
    public function currentRun(int $pluginId): ?ImportRunRecord
    {
        $row = $this->rows()->where('plugin_id', $pluginId)->whereIn('state', [ImportRunState::Waiting->value, ImportRunState::Running->value])->orderByDesc('id')->first();

        return $row === null ? null : $this->asNow(self::record($row));
    }

    /**
     * The entries of some of a run's records it could not place, each with whether it is settled since, the
     * person and the record here it names as they stand now, its differences, and its address at the source,
     * which the source gives through its guard: a refusal or a fault there reads as none.
     *
     * @param  ImportRunRecord  $run  The run.
     * @param  list<object{type: string, source_reference: string, reason: string, not_placed: bool, linkable: ?bool, person_id: int|string|null, name?: ?string, at?: ?string, record_type?: ?string, record_id?: int|string|null, step?: ?string, step_at?: ?string, differences?: ?string}>  $rows  Their rows.
     * @param  ?ImportRecordLinks  $links  The source that gives the address of a record; null for none.
     * @return list<UnplacedEntry>
     */
    private function entriesOf(ImportRunRecord $run, array $rows, ?ImportRecordLinks $links): array
    {
        $people = Person::query()->whereIn('id', array_values(array_filter(array_map(static fn (object $row): ?int => $row->person_id === null ? null : (int) $row->person_id, $rows))))->get()->keyBy('id');
        $keys = [];
        foreach ($rows as $row) {
            // Not there before the migration that names each line's record has run.
            $type = isset($row->record_type) ? PluginReferenceType::tryFrom($row->record_type) : null;
            if ($type !== null && isset($row->record_id)) {
                $keys[$type->value][] = (int) $row->record_id;
            }
        }
        $records = [];
        foreach ($keys as $type => $wanted) {
            $records[$type] = $this->references->byKeys(PluginReferenceType::from($type), $wanted);
        }
        $references = array_map(static fn (object $row): string => $row->source_reference, $rows);
        $linked = array_fill_keys($this->columns->live(ImportLink::query())->where('plugin_id', $run->pluginId)->where('type', ImportLinkType::Person->value)
            ->whereIn('source_reference', $references)->pluck('source_reference')->all(), true);
        $entries = [];
        foreach ($rows as $row) {
            /** @var ?Person $person */
            $person = $row->person_id === null ? null : $people[(int) $row->person_id] ?? null;
            $linkable = $row->not_placed && $row->type === ImportType::People->value && ($row->linkable ?? true);
            $settled = $linkable && isset($linked[$row->source_reference]);
            $recordType = isset($row->record_type) ? PluginReferenceType::tryFrom($row->record_type) : null;
            $record = $recordType === null || ! isset($row->record_id) ? null : $records[$recordType->value][(int) $row->record_id] ?? null;
            $entries[] = new UnplacedEntry(
                $row->type,
                $row->source_reference,
                $row->reason,
                $person === null ? null : Reference::of($person),
                $settled,
                $linkable && ! $settled,
                $row->name ?? null,
                isset($row->at) ? self::day($row->at) : null,
                $recordType,
                $record,
                self::differencesOf($row->differences ?? null),
                $row->step ?? null,
                isset($row->step_at) ? ImportStepPlace::tryFrom($row->step_at) : null,
                $links?->recordUrl($row->type, $row->source_reference),
            );
        }

        return $entries;
    }

    /**
     * A line's differences as stored, read back.
     *
     * @param  ?string  $stored  The stored list, as JSON; null for none.
     * @return list<array{field: string, source: ?string, here: ?string}>
     */
    private static function differencesOf(?string $stored): array
    {
        if ($stored === null) {
            return [];
        }
        $list = json_decode($stored, true, 4, JSON_THROW_ON_ERROR);
        $differences = [];
        foreach (is_array($list) ? $list : [] as $one) {
            if (is_array($one) && is_string($one['field'] ?? null)) {
                $source = $one['source'] ?? null;
                $here = $one['here'] ?? null;
                $differences[] = ['field' => $one['field'], 'source' => is_string($source) ? $source : null, 'here' => is_string($here) ? $here : null];
            }
        }

        return $differences;
    }

    /**
     * Whether the newest finished full run of the whole source, or an incremental run that finished since
     * it, lists a record of a type as not placed, so an admin may settle it by hand (MIG-3, MIG-6). A
     * refresh of one person is a run of its own that lists only that person's records, so it changes
     * nothing of which records can be linked. A listing can outlive the record's placing by a later
     * incremental run until the next full run; that is harmless, since a hand link refuses a record that
     * is linked already ({@see HandLinks::linkPerson()}).
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportType  $type  The type.
     * @param  string  $reference  The source's id for the record.
     */
    public function latestListsAsNotPlaced(int $pluginId, ImportType $type, string $reference): bool
    {
        $latest = $this->latestWholeRun($pluginId);
        if ($latest === null) {
            return false;
        }
        $runs = $this->rows()->select('id')->where('plugin_id', $pluginId)->where('state', ImportRunState::Finished->value)->whereNull('person_id')
            ->where(static fn (Builder $either): Builder => $either->where('id', $latest)->orWhere(static fn (Builder $later): Builder => $later->where('id', '>', $latest)->where('type', ImportRunType::Incremental->value)));

        return $this->store->table(WorkingTable::ImportUnplacedRecords)->whereIn('import_run_id', $runs)
            ->where('type', $type->value)->where('source_reference', $reference)->where('not_placed', true)
            ->where(static fn (Builder $line): Builder => $line->whereNull('linkable')->orWhere('linkable', true))->exists();
    }

    /**
     * The row key of the newest finished full run of the whole source, refreshes of one person left out;
     * null while none has finished.
     *
     * @param  int  $pluginId  The source's plugin record.
     */
    public function latestWholeRun(int $pluginId): ?int
    {
        $latest = $this->rows()->where('plugin_id', $pluginId)->where('state', ImportRunState::Finished->value)->whereNull('person_id')->where('type', ImportRunType::Full->value)->max('id');

        return $latest === null ? null : (int) $latest;
    }

    /**
     * The newest run of the whole source that wrote what it read, finished or failed, of either type: the
     * one the schedule spaces the next run from (MIG-6). Null while there is none.
     *
     * @param  int  $pluginId  The source's plugin record.
     */
    public function newestRealRun(int $pluginId): ?ImportRunRecord
    {
        $row = $this->rows()->where('plugin_id', $pluginId)->whereIn('state', [ImportRunState::Finished->value, ImportRunState::Failed->value])
            ->whereNull('person_id')->where('dry_run', false)->orderByDesc('id')->first();

        return $row === null ? null : self::record($row);
    }

    /**
     * The newest full run of the whole source that wrote what it read and finished (MIG-6): an incremental
     * run follows it, and the schedule starts the next full run from it. Null while there is none.
     *
     * @param  int  $pluginId  The source's plugin record.
     */
    public function newestFinishedFullRun(int $pluginId): ?ImportRunRecord
    {
        $row = $this->rows()->where('plugin_id', $pluginId)->where('state', ImportRunState::Finished->value)
            ->whereNull('person_id')->where('dry_run', false)->where('type', ImportRunType::Full->value)->orderByDesc('id')->first();

        return $row === null ? null : self::record($row);
    }

    /**
     * Whether a run's comparison counts invoices or payments still to bring, which a later full run reads
     * (MIG-3, MIG-6). Read from its comparison's lines, never stored. Sessions are not counted: a session the
     * source never answers whole waits on every run, and must not keep the schedule on full runs.
     *
     * @param  ImportRunRecord  $run  The run.
     */
    public function leftToBring(ImportRunRecord $run): bool
    {
        return $this->store->table(WorkingTable::ImportComparisonRows)->where('import_run_id', $run->id)
            ->whereIn('measure', [MoneyImport::INVOICES_TO_BRING, MoneyImport::PAYMENTS_TO_BRING])
            ->where('source_figure', '>', 0)->exists();
    }

    /**
     * One page of a run's comparison with its source, in its order: what is counted, on both sides. Empty until the
     * run finishes.
     *
     * @return Page<ImportComparisonRow>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function comparisonPage(ImportRunRecord $run, PageRequest $page): Page|Refusal
    {
        $query = $this->store->table(WorkingTable::ImportComparisonRows)->where('import_run_id', $run->id)->orderBy('position');
        $found = $this->pager->page($query, $page);
        if ($found instanceof Refusal) {
            return $found;
        }

        return $found->withItems(array_map(static function (mixed $row): ImportComparisonRow {
            /** @var object{measure: string, source_figure: int|string, here_figure: int|string} $row */
            return ImportComparisonRow::of(new ImportComparisonLine($row->measure, (int) $row->source_figure, (int) $row->here_figure));
        }, $found->items));
    }

    /**
     * Everything an answer about some runs names: each with its source's id, its person's and its
     * starter's, each the person kept where that record was merged since, in their order, and how many of the people's records it could not place an admin has since linked by hand.
     *
     * @param  list<ImportRunRecord>  $runs  The runs.
     * @return list<ImportRunView>
     *
     * @throws \LogicException When a stored starter is not a public id, which only a broken row can be.
     */
    public function views(array $runs): array
    {
        if ($runs === []) {
            return [];
        }
        $plugins = PluginRecord::query()->whereIn('id', array_values(array_unique(array_map(static fn (ImportRunRecord $run): int => $run->pluginId, $runs))))->get()->keyBy('id');
        $personIds = array_values(array_filter(array_map(static fn (ImportRunRecord $run): ?int => $run->personId, $runs), static fn (?int $id): bool => $id !== null));
        $people = Person::query()->whereIn('id', $personIds)->get()->keyBy('id');
        $settled = [];
        $counts = $this->store->table(WorkingTable::ImportUnplacedRecords)->join('import_runs', 'import_runs.id', '=', 'import_unplaced_records.import_run_id')
            ->whereIn('import_unplaced_records.import_run_id', array_map(static fn (ImportRunRecord $run): int => $run->id, $runs))
            ->where('import_unplaced_records.not_placed', true)->where('import_unplaced_records.type', ImportType::People->value)
            ->whereExists(fn (Builder $links): Builder => $this->columns->live($links->selectRaw('1')->from('import_links')->whereColumn('import_links.plugin_id', 'import_runs.plugin_id')
                ->where('import_links.type', ImportLinkType::Person->value)->whereColumn('import_links.source_reference', 'import_unplaced_records.source_reference')))
            ->groupBy('import_unplaced_records.import_run_id')->selectRaw('import_unplaced_records.import_run_id as run_id, count(*) as settled')->get();
        foreach ($counts as $count) {
            /** @var object{run_id: int|string, settled: int|string} $count */
            $settled[(int) $count->run_id] = (int) $count->settled;
        }
        $starters = array_values(array_filter(array_map(static fn (ImportRunRecord $run): ?string => $run->startedByPerson, $runs), static fn (?string $id): bool => $id !== null));
        $starterKeys = $this->keys->referencesOf(array_map(static fn (ImportRunRecord $run): ?int => $run->startedByIntegrationKey, $runs));
        $keptFor = $this->people->resolveMergedIds(array_values(array_unique([...array_values(array_map(static fn (Person $person): string => $person->public_id, $people->all())), ...$starters])));

        $views = [];
        foreach ($runs as $run) {
            /** @var PluginRecord $plugin */
            $plugin = $plugins[$run->pluginId];
            /** @var ?Person $person */
            $person = $run->personId === null ? null : $people[$run->personId];
            $startedBy = $person === null ? null : PublicId::fromText($keptFor[$person->public_id] ?? $person->public_id);
            $starter = $run->startedByPerson === null ? null : PublicId::fromText($keptFor[$run->startedByPerson] ?? $run->startedByPerson);
            if ($starter instanceof Refusal) {
                throw new \LogicException('A run names who started it by their public id.');
            }
            $views[] = new ImportRunView($run, $plugin->publicId(), $startedBy instanceof PublicId ? $startedBy : null, $settled[$run->id] ?? 0, $starter, $starterKeys[$run->startedByIntegrationKey ?? 0] ?? null);
        }

        return $views;
    }

    /**
     * A builder over the runs, for reading.
     */
    private function rows(): Builder
    {
        return $this->store->table(WorkingTable::ImportRuns);
    }

    /**
     * The time now, as the table keeps it.
     */
    private function moment(): string
    {
        return CarbonImmutable::instance($this->clock->now())->utc()->format(self::MOMENT_FORMAT);
    }

    /**
     * A run as its row holds it.
     *
     * @param  object  $row  The row's columns.
     *
     * @throws \LogicException When the stored id is not a public id, which only a broken row can be.
     */
    private static function record(object $row): ImportRunRecord
    {
        /** @var object{id: int|string, public_id: string, plugin_id: int|string, person_id: int|string|null, started_by_person: ?string, dry_run: bool, state: string, made_count: int|string, changed_count: int|string, unchanged_count: int|string, unplaced_count: int|string, refused_count: int|string, possible_duplicate_count: int|string, failure: ?string, created_at: string, started_at: ?string, finished_at: ?string, started_by_integration_key_id?: int|string|null, type?: string, changed_since?: ?string} $row */
        $publicId = PublicId::fromText($row->public_id);
        if (! $publicId instanceof PublicId) {
            throw new \LogicException('A run is named by a public id.');
        }

        return new ImportRunRecord(
            id: (int) $row->id,
            publicId: $publicId,
            pluginId: (int) $row->plugin_id,
            personId: $row->person_id === null ? null : (int) $row->person_id,
            startedByPerson: $row->started_by_person,
            dryRun: (bool) $row->dry_run,
            state: ImportRunState::from($row->state),
            madeCount: (int) $row->made_count,
            changedCount: (int) $row->changed_count,
            unchangedCount: (int) $row->unchanged_count,
            unplacedCount: (int) $row->unplaced_count,
            refusedCount: (int) $row->refused_count,
            possibleDuplicateCount: (int) $row->possible_duplicate_count,
            failure: $row->failure,
            createdAt: self::day($row->created_at),
            startedAt: $row->started_at === null ? null : self::day($row->started_at),
            finishedAt: $row->finished_at === null ? null : self::day($row->finished_at),
            // Not there before the migration that keeps the key has run.
            startedByIntegrationKey: isset($row->started_by_integration_key_id) ? (int) $row->started_by_integration_key_id : null,
            // Not there before the migration that types each run has run: a run with no type is a full run.
            type: isset($row->type) ? ImportRunType::from($row->type) : ImportRunType::Full,
            changedSince: isset($row->changed_since) ? self::day($row->changed_since) : null,
        );
    }

    /**
     * A stored moment as read.
     *
     * @param  string  $stored  The moment as the database gives it.
     */
    private static function day(string $stored): \DateTimeImmutable
    {
        return CarbonImmutable::parse($stored)->utc()->toDateTimeImmutable();
    }

    /**
     * The refusal of a start while another run or start of the source is in progress.
     *
     * @param  InstalledPlugin  $plugin  The source.
     */
    public static function inProgress(InstalledPlugin $plugin): Refusal
    {
        return new Refusal(
            RefusalCode::RunInProgress,
            "A run of {$plugin->name()} is already waiting or running. Try again when it has ended.",
            'One run of an import source at a time; listImportRuns shows the one in progress.',
        );
    }

    /**
     * The refusal of an incremental run while no full run of the source that wrote what it read has finished,
     * since there is nothing for it to follow (MIG-6).
     *
     * @param  InstalledPlugin  $plugin  The source.
     */
    public static function fullRunNeeded(InstalledPlugin $plugin): Refusal
    {
        return new Refusal(
            RefusalCode::FullRunNeeded,
            "An incremental run of {$plugin->name()} needs a full run that finished first. Start a full run.",
            'An incremental run follows the newest finished full run of the source that was not a dry run, and there is none; start one with type full.',
        );
    }

    /**
     * The refusal of a plugin that is not an import source in use.
     */
    public static function notASource(): Refusal
    {
        return new Refusal(
            RefusalCode::UnknownReference,
            'That is not an import source in use.',
            'pluginId names no plugin of the importSourceInterface capability that is in use; listPlugins shows them.',
            ['pluginId' => 'No import source in use has this id.'],
        );
    }
}
