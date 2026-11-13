<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSource;
use App\Contracts\NamedLock;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CredentialKind;
use App\Enums\Imports\ImportLinkKind;
use App\Enums\Integrations\ImportKind;
use App\Enums\LogContextKey;
use App\Models\Imports\ImportRun;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Audit\Actor;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportTally;
use App\Support\Imports\SourceRefused;
use App\Support\Integrations\InstalledProvider;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Log\Context\Repository;
use Psr\Log\LoggerInterface;

/**
 * Works one import run (docs/design.md MIG-2, MIG-3, MIG-6, MIG-22, MIG-29): it knows no product. It asks
 * the run's import source, through the registry's guard, for every record of each kind the mirror holds
 * that the source declares it reads (people, and the households they name; then memberships), a page at
 * a time, places each through {@see PeopleImport} and {@see MembershipImport}, and ends the run with its
 * counts, what it could not place and its comparison.
 *
 * Everything it writes is written as the import: the actor's origin is the import, so the announcer
 * writes no hook for it (MIG-22), and the memberships writer lets it write what the source bills and
 * nothing else (MIG-14, MIG-25). What the import brings is kept as a record and acted on by nobody;
 * code that acts on a derived state checks its own starting point (MIG-23). A dry run does all of it
 * inside one transaction that it then rolls back, so it writes nothing but the run's own rows and
 * reports what a real run would do. A refresh of one person is the same run, kept to the records of that
 * person and their memberships.
 *
 * Safe to run twice: it works a run only while that run is waiting, and only while it holds the run lock
 * of the run's source, so a second worker given the same run leaves it. A source that refuses a read
 * fails the run with its words; anything unexpected fails it too, and is logged.
 */
final readonly class ImportEngine
{
    /** How many records it asks for at a time. */
    public const int PAGE = 100;

    /** The most pages it reads of one kind before it calls a source endless. */
    public const int MAXIMUM_PAGES = 10000;

    /**
     * @param  ConnectionInterface  $database  The transaction a dry run rolls back.
     * @param  ActorContext  $actors  Sets the import as the actor.
     * @param  NamedLock  $locks  The run lock.
     * @param  ImportRuns  $runs  The runs.
     * @param  ProviderRegistry  $registry  Hands the source over, guarded.
     * @param  PeopleImport  $people  Places people and households.
     * @param  MembershipImport  $memberships  Places memberships.
     * @param  ImportLinks  $links  The link of the person a refresh is about.
     * @param  ImportComparison  $comparison  The comparison.
     * @param  Repository  $context  Laravel's Context: the request id the run was started under.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionInterface $database,
        private ActorContext $actors,
        private NamedLock $locks,
        private ImportRuns $runs,
        private ProviderRegistry $registry,
        private PeopleImport $people,
        private MembershipImport $memberships,
        private ImportLinks $links,
        private ImportComparison $comparison,
        private Repository $context,
        private LoggerInterface $log,
    ) {}

    /**
     * Work a run, if it is waiting and nobody else is working its source.
     *
     * @param  string  $runId  The run's public id.
     * @return ?ImportRun The run as it ended; null when it was not this call's to work.
     */
    public function run(string $runId): ?ImportRun
    {
        $run = $this->runs->find($runId);
        if ($run === null) {
            $this->log->warning('An import run to work is gone', ['importRunId' => $runId]);

            return null;
        }
        $lock = ImportRuns::RUN_LOCK.$run->provider_id;
        if (! $this->locks->takeForSession($lock, 0.0)) {
            $this->log->info('An import run was left: another worker works its source', ['importRunId' => $runId]);

            return null;
        }
        try {
            return $this->actors->actingAs($this->actorFor($run), fn (): ?ImportRun => $this->work($run));
        } finally {
            $this->locks->releaseSession($lock);
        }
    }

    /**
     * Work a run, as the import, under its source's run lock.
     *
     * @param  ImportRun  $run  The run.
     */
    private function work(ImportRun $run): ?ImportRun
    {
        if (! $this->runs->markRunning($run)) {
            return null;
        }
        $tally = new ImportTally;
        $provider = $this->runs->providerOf($run);
        $source = $provider === null ? null : $this->registry->importSource($provider);
        if ($provider === null || $provider->recordId === null || ! $source instanceof ImportSource) {
            $why = $source instanceof Refusal ? $source->message : 'Its import source is no longer installed.';

            return $this->runs->finish($run, $tally, [], $why);
        }
        $this->log->info('Import run started', ['importRunId' => $run->public_id, 'dryRun' => $run->dry_run]);
        $comparison = [];
        $failure = null;
        try {
            if ($run->dry_run) {
                $this->database->beginTransaction();
                try {
                    $comparison = $this->readAndPlace($run, $provider, $provider->recordId, $source, $tally);
                } finally {
                    $this->database->rollBack();
                }
            } else {
                $comparison = $this->readAndPlace($run, $provider, $provider->recordId, $source, $tally);
            }
        } catch (SourceRefused $refused) {
            $failure = 'The source refused a read: '.$refused->refusal->message;
            $this->log->warning('An import run failed: its source refused a read', ['importRunId' => $run->public_id, 'code' => $refused->refusal->code->value]);
        } catch (\Throwable $thrown) {
            $failure = 'It stopped on an unexpected failure ('.$thrown::class.').';
            $this->log->error('An import run failed', ['importRunId' => $run->public_id, 'error' => $thrown::class, 'message' => $thrown->getMessage()]);
        }
        $ended = $this->runs->finish($run, $tally, $comparison, $failure);
        $this->log->info('Import run ended', ['importRunId' => $run->public_id, 'state' => $ended->state->value, 'made' => $ended->made_count, 'changed' => $ended->changed_count, 'unchanged' => $ended->unchanged_count, 'unplaced' => $ended->unplaced_count, 'refused' => $ended->refused_count]);

        return $ended;
    }

    /**
     * Read every record of the kinds the mirror holds and place each, then compare.
     *
     * @param  ImportRun  $run  The run.
     * @param  InstalledProvider  $provider  Its source, as installed.
     * @param  int  $providerId  Its source's provider record.
     * @param  ImportSource  $source  Its source, guarded.
     * @param  ImportTally  $tally  What the run does.
     * @return list<array{measure: string, source: int, here: int}> The comparison.
     *
     * @throws SourceRefused When the source refuses a read.
     */
    private function readAndPlace(ImportRun $run, InstalledProvider $provider, int $providerId, ImportSource $source, ImportTally $tally): array
    {
        $only = null;
        $person = $this->runs->personOf($run);
        if ($run->person_id !== null) {
            $link = $person === null ? null : $this->links->to($providerId, ImportLinkKind::Person, $person->id);
            if ($link === null) {
                throw new SourceRefused(new Refusal(RefusalCode::NotFound, 'This person did not come from this source.', 'No link from the source names the person.'));
            }
            $only = $link->source_reference;
        }
        if ($provider->can(ImportKind::People->ability())) {
            $this->each($source, ImportKind::People, function (ImportedRecord $record) use ($providerId, $tally, $only): void {
                if ($only === null || $record->outsideId === $only) {
                    $this->people->place($providerId, $record, $tally);
                }
            });
            $this->people->placeHouseholds($providerId, $tally);
        }
        if ($provider->can(ImportKind::Memberships->ability())) {
            $planMap = $this->memberships->planMap($provider->name());
            $this->each($source, ImportKind::Memberships, function (ImportedRecord $record) use ($providerId, $planMap, $tally, $only): void {
                if ($only === null || ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE) === $only) {
                    $this->memberships->place($providerId, $record, $planMap, $tally);
                }
            });
        }

        return $this->comparison->rows($providerId, $tally, $only === null);
    }

    /**
     * Read every record of a kind, a page at a time, and hand each on.
     *
     * @param  ImportSource  $source  The source, guarded.
     * @param  ImportKind  $kind  The kind.
     * @param  \Closure(ImportedRecord): void  $place  What is done with each record.
     *
     * @throws SourceRefused When the source refuses a read, or gives pages without end.
     */
    private function each(ImportSource $source, ImportKind $kind, \Closure $place): void
    {
        $cursor = null;
        $pages = 0;
        do {
            $page = $source->read(new ImportRequest($kind, $cursor, null, self::PAGE));
            if ($page instanceof Refusal) {
                throw new SourceRefused($page);
            }
            foreach ($page->records as $record) {
                if ($record->kind === $kind) {
                    $place($record);
                }
            }
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MAXIMUM_PAGES);
        if ($cursor !== null) {
            throw new SourceRefused(new Refusal(RefusalCode::Unavailable, "The source gave more than {$pages} pages of {$kind->value}.", 'The source\'s pages did not come to an end.'));
        }
    }

    /**
     * The actor of a run: the system, as the import, for the person who started it.
     *
     * @param  ImportRun  $run  The run.
     */
    private function actorFor(ImportRun $run): Actor
    {
        $requestId = $this->context->get(LogContextKey::RequestId->value);

        return new Actor(
            origin: ActorOrigin::Import,
            kind: ActorKind::System,
            credentialKind: CredentialKind::None,
            requestId: is_string($requestId) ? $requestId : null,
            forPersonId: $run->started_by_person,
            cause: 'importRun:'.$run->public_id,
        );
    }
}
