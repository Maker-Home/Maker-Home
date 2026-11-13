<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\NamedLock;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Imports\ImportRunState;
use App\Enums\Integrations\Capability;
use App\Jobs\Imports\RunImport;
use App\Models\Imports\ImportComparisonRow;
use App\Models\Imports\ImportRun;
use App\Models\Imports\ImportUnplacedRecord;
use App\Models\Integrations\ProviderRecord;
use App\Models\People\Person;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Imports\ImportRunFilter;
use App\Support\Imports\ImportRunView;
use App\Support\Imports\ImportTally;
use App\Support\Integrations\InstalledProvider;
use App\Support\PublicId;
use App\Support\Refusal;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Psr\Clock\ClockInterface;

/**
 * The import runs (docs/design.md MIG-3, MIG-29): the one place a run is started, moved through its
 * states, given its results, found and listed.
 *
 * One run of a source at a time: starting one takes the source's lock for its transaction and refuses
 * with `runInProgress` while another of that source waits or runs, so two starts at once cannot both
 * pass. A run left running by a worker that stopped holds no run lock, and is marked failed when the
 * next start finds it so, never worked again. A run that is started is pushed to the job queue in the
 * transaction that writes it, unless its starter runs it at once.
 */
final readonly class ImportRuns
{
    /** The front of the name of the lock a start takes for its transaction. */
    public const string START_LOCK = 'imports.start.';

    /** The front of the name of the lock a run holds while it works. */
    public const string RUN_LOCK = 'imports.run.';

    /**
     * @param  ConnectionInterface  $database  The transaction of each write.
     * @param  NamedLock  $locks  The start lock and the run lock.
     * @param  Dispatcher  $jobs  Pushes a run to the job queue.
     * @param  ProviderRegistry  $registry  The import sources.
     * @param  CursorPager  $pager  Pages the lists.
     * @param  ClockInterface  $clock  When a run starts and ends.
     */
    public function __construct(
        private ConnectionInterface $database,
        private NamedLock $locks,
        private Dispatcher $jobs,
        private ProviderRegistry $registry,
        private CursorPager $pager,
        private ClockInterface $clock,
    ) {}

    /**
     * Start a run: write it as waiting and, unless it is run at once, push it to the job queue.
     *
     * @param  InstalledProvider  $provider  The import source, handed and of the capability.
     * @param  bool  $dryRun  Whether it writes nothing.
     * @param  ?Person  $person  The one person it brings up to date; null for a whole run.
     * @param  ?PublicId  $startedBy  Who started it; null for a run on a schedule.
     * @param  bool  $queued  Whether it goes to the job queue; false when its starter runs it now.
     * @return ImportRun|Refusal A refusal with code `runInProgress` while another run of the source waits
     *                           or runs, or `unknownReference` for a provider that is not an import source
     *                           in use.
     */
    public function start(InstalledProvider $provider, bool $dryRun, ?Person $person, ?PublicId $startedBy, bool $queued = true): ImportRun|Refusal
    {
        $providerId = $provider->recordId;
        if ($providerId === null || $provider->manifest->capability !== Capability::ImportSource || ! $provider->state->isHanded() || $provider->unfit !== null) {
            return self::notASource();
        }

        return $this->database->transaction(function () use ($provider, $providerId, $dryRun, $person, $startedBy, $queued): ImportRun|Refusal {
            $this->locks->takeForTransaction(self::START_LOCK.$providerId, 10.0);
            $this->failStale($providerId);
            if (ImportRun::query()->where('provider_id', $providerId)->whereIn('state', [ImportRunState::Waiting->value, ImportRunState::Running->value])->exists()) {
                return new Refusal(
                    RefusalCode::RunInProgress,
                    "A run of {$provider->name()} is already waiting or running. Try again when it has ended.",
                    'One run of an import source at a time; listImportRuns shows the one in progress.',
                );
            }
            $run = new ImportRun([
                'provider_id' => $providerId,
                'person_id' => $person?->id,
                'started_by_person' => $startedBy?->value,
                'dry_run' => $dryRun,
                'state' => ImportRunState::Waiting,
                'made_count' => 0,
                'changed_count' => 0,
                'unchanged_count' => 0,
                'unplaced_count' => 0,
                'refused_count' => 0,
                'possible_duplicate_count' => 0,
                'failure' => null,
                'started_at' => null,
                'finished_at' => null,
            ]);
            $run->save();
            if ($queued) {
                $this->jobs->dispatch(new RunImport($run->public_id));
            }

            return $run;
        });
    }

    /**
     * Move a waiting run to running, once.
     *
     * @param  ImportRun  $run  The run.
     * @return bool Whether it was waiting and now runs; false when another took it or it ended.
     */
    public function markRunning(ImportRun $run): bool
    {
        return $this->database->transaction(function () use ($run): bool {
            $fresh = ImportRun::query()->whereKey($run->id)->lockForUpdate()->first();
            if ($fresh === null || $fresh->state !== ImportRunState::Waiting) {
                return false;
            }
            $fresh->state = ImportRunState::Running;
            $fresh->started_at = $this->now();
            $fresh->save();
            $run->setRawAttributes($fresh->getAttributes(), true);

            return true;
        });
    }

    /**
     * End a run with what it did: its counts, what it could not place, its comparison, and why it failed
     * where it did.
     *
     * @param  ImportRun  $run  The run, running.
     * @param  ImportTally  $tally  What it did.
     * @param  list<array{measure: string, source: int, here: int}>  $comparison  Its comparison, in order.
     * @param  ?string  $failure  Why it failed, for an admin; null when it finished.
     */
    public function finish(ImportRun $run, ImportTally $tally, array $comparison, ?string $failure): ImportRun
    {
        return $this->database->transaction(function () use ($run, $tally, $comparison, $failure): ImportRun {
            foreach ($tally->unplacedRecords() as $unplaced) {
                (new ImportUnplacedRecord([
                    'import_run_id' => $run->id,
                    'kind' => $unplaced['kind'],
                    'source_reference' => $unplaced['reference'],
                    'reason' => $unplaced['reason'],
                ]))->save();
            }
            foreach ($comparison as $position => $row) {
                (new ImportComparisonRow([
                    'import_run_id' => $run->id,
                    'position' => $position,
                    'measure' => $row['measure'],
                    'source_figure' => $row['source'],
                    'here_figure' => $row['here'],
                ]))->save();
            }
            $run->state = $failure === null ? ImportRunState::Finished : ImportRunState::Failed;
            $run->made_count = $tally->counted(ImportOutcome::Made);
            $run->changed_count = $tally->counted(ImportOutcome::Changed);
            $run->unchanged_count = $tally->counted(ImportOutcome::Unchanged);
            $run->unplaced_count = $tally->counted(ImportOutcome::Unplaced);
            $run->refused_count = $tally->counted(ImportOutcome::Refused);
            $run->possible_duplicate_count = $tally->possibleDuplicates;
            $run->failure = $failure;
            $run->finished_at = $this->now();
            $run->save();

            return $run;
        });
    }

    /**
     * A run by its public id, or null.
     *
     * @param  string  $publicId  The id as it arrived.
     */
    public function find(string $publicId): ?ImportRun
    {
        return ImportRun::query()->where('public_id', $publicId)->first();
    }

    /**
     * The import source a run reads, as installed now; null when it is no longer installed.
     *
     * @param  ImportRun  $run  The run.
     */
    public function providerOf(ImportRun $run): ?InstalledProvider
    {
        foreach ($this->registry->installed() as $provider) {
            if ($provider->recordId === $run->provider_id) {
                return $provider;
            }
        }

        return null;
    }

    /**
     * The import sources in use, in name order.
     *
     * @return list<InstalledProvider>
     */
    public function sources(): array
    {
        return $this->registry->ofCapability(Capability::ImportSource);
    }

    /**
     * The person a refresh brings up to date, or null for a whole run.
     *
     * @param  ImportRun  $run  The run.
     */
    public function personOf(ImportRun $run): ?Person
    {
        return $run->person_id === null ? null : Person::query()->whereKey($run->person_id)->first();
    }

    /**
     * One page of the runs, the newest first.
     *
     * @param  ImportRunFilter  $filter  Which runs.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<ImportRunView>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function page(ImportRunFilter $filter, PageRequest $page): Page|Refusal
    {
        $query = ImportRun::query()->orderByDesc('id');
        if ($filter->providerId !== null) {
            $query->whereIn('provider_id', ProviderRecord::query()->select('id')->where('public_id', $filter->providerId));
        }
        if ($filter->state !== null) {
            $query->where('state', $filter->state->value);
        }
        /** @var Builder<Model> $query The pager takes any model's query. */
        $found = $this->pager->page($query, $page);
        if ($found instanceof Refusal) {
            return $found;
        }
        /** @var list<ImportRun> $runs */
        $runs = $found->items;

        return new Page($this->views($runs), $found->nextCursor);
    }

    /**
     * One page of what a run could not place, in the order it was met.
     *
     * @param  ImportRun  $run  The run.
     * @param  PageRequest  $page  The page asked for.
     * @return Page<ImportUnplacedRecord>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function unplacedPage(ImportRun $run, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = ImportUnplacedRecord::query()->where('import_run_id', $run->id)->orderBy('id');

        /** @var Page<ImportUnplacedRecord>|Refusal */
        return $this->pager->page($query, $page);
    }

    /**
     * Everything an answer about some runs names: each with its source's id, its person's, and its
     * comparison, in their order.
     *
     * @param  list<ImportRun>  $runs  The runs.
     * @return list<ImportRunView>
     */
    public function views(array $runs): array
    {
        if ($runs === []) {
            return [];
        }
        $providers = ProviderRecord::query()->whereIn('id', array_values(array_unique(array_map(static fn (ImportRun $run): int => $run->provider_id, $runs))))->get()->keyBy('id');
        $personIds = array_values(array_filter(array_map(static fn (ImportRun $run): ?int => $run->person_id, $runs), static fn (?int $id): bool => $id !== null));
        $people = Person::query()->whereIn('id', $personIds)->get()->keyBy('id');
        $rows = ImportComparisonRow::query()->whereIn('import_run_id', array_map(static fn (ImportRun $run): int => $run->id, $runs))->orderBy('position')->get()->groupBy('import_run_id');

        $views = [];
        foreach ($runs as $run) {
            /** @var ProviderRecord $provider */
            $provider = $providers[$run->provider_id];
            /** @var ?Person $person */
            $person = $run->person_id === null ? null : $people[$run->person_id];
            /** @var list<ImportComparisonRow> $comparison */
            $comparison = array_values(($rows[$run->id] ?? collect())->all());
            $views[] = new ImportRunView($run, $provider->publicId(), $person?->publicId(), $comparison);
        }

        return $views;
    }

    /**
     * Mark failed every run of a source left running by a worker that stopped: one whose run lock nobody
     * holds, which this connection proves by taking it.
     *
     * @param  int  $providerId  The source's provider record.
     */
    private function failStale(int $providerId): void
    {
        $running = ImportRun::query()->where('provider_id', $providerId)->where('state', ImportRunState::Running->value)->get();
        if ($running->isEmpty() || ! $this->locks->takeForSession(self::RUN_LOCK.$providerId, 0.0)) {
            return;
        }
        try {
            foreach ($running as $run) {
                $run->state = ImportRunState::Failed;
                $run->failure = 'Its worker stopped before it ended.';
                $run->finished_at = $this->now();
                $run->save();
            }
        } finally {
            $this->locks->releaseSession(self::RUN_LOCK.$providerId);
        }
    }

    /**
     * The time now, as the records keep it.
     */
    private function now(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->clock->now());
    }

    /**
     * The refusal of a provider that is not an import source in use.
     */
    public static function notASource(): Refusal
    {
        return new Refusal(
            RefusalCode::UnknownReference,
            'That is not an import source in use.',
            'providerId names no provider of the importSource capability that is in use; listProviders shows them.',
            ['providerId' => 'No import source in use has this id.'],
        );
    }
}
