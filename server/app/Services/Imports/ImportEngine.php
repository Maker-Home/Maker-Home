<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSource;
use App\Contracts\NamedLock;
use App\Contracts\People\Households;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CredentialKind;
use App\Enums\Imports\ImportLinkKind;
use App\Enums\Integrations\ImportKind;
use App\Enums\LogContextKey;
use App\Models\People\Person;
use App\Services\Integrations\ProviderRegistry;
use App\Support\Audit\Actor;
use App\Support\Database\DatabaseFailure;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\ImportTally;
use App\Support\Imports\SourceRefused;
use App\Support\Integrations\InstalledProvider;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Log\Context\Repository;
use Psr\Log\LoggerInterface;

/**
 * Works one import run (docs/design.md MIG-2, MIG-3, MIG-6, MIG-22, MIG-29, R86): it knows no product.
 * It first reads, through the registry's guard, every record of each kind the mirror holds that the
 * source declares it reads (people, and the households they name; then memberships; then invoices and
 * payments), a page at a time and outside any transaction, keeping one record for each source id. Only
 * then does it place them, through {@see PeopleImport}, {@see MembershipImport} and {@see MoneyImport},
 * and end the run with its counts, what it could not place and its comparison. So the calls to the
 * source, which are paced and take minutes, hold no transaction and no lock on a record.
 *
 * Everything it writes is written as the import: the actor's origin is the import, so the announcer
 * writes no hook for it (MIG-22), and the memberships writer lets it write what the source bills and
 * nothing else (MIG-14, MIG-25). The actor is for the person who started the run or, for a run on a
 * schedule, the person the scheduler acts for (AUD-4). What the import brings is kept as a record and
 * acted on by nobody; code that acts on a derived state checks its own starting point (MIG-23). A dry run
 * places everything inside one transaction that it then rolls back, so it writes nothing but the run's
 * own rows and reports what a real run would do; that transaction lasts as long as the placing, never
 * the reading. A refresh of one person is the same run, kept to the records of that person and their
 * memberships, every record of the source linked to them included, and of the memberships of the person
 * who pays for their household, whose records its membership's dates come from (R87); it asks the source
 * for those people alone, by their ids.
 *
 * A run is worked only by whoever holds the run lock of its source: a queued run by the worker that
 * takes the lock and finds it still waiting, a run started to be worked at once by the starter, which
 * takes the lock before the run is written. A source that refuses a read fails the run with its words;
 * anything unexpected fails it too, with its class alone, and is logged as the database failure
 * describes it, never with a person's details.
 */
final readonly class ImportEngine
{
    /** How many records it asks for at a time. */
    public const int PAGE = 100;

    /** The most pages it reads of one kind before it calls a source endless. */
    public const int MAXIMUM_PAGES = 10000;

    /** How long a worker waits for the run lock, held for a moment by a start that checks for stale runs. */
    public const float RUN_LOCK_WAIT_SECONDS = 5.0;

    /**
     * @param  ConnectionInterface  $database  The transaction a dry run rolls back.
     * @param  ActorContext  $actors  Sets the import as the actor.
     * @param  NamedLock  $locks  The run lock.
     * @param  ImportRuns  $runs  The runs.
     * @param  ProviderRegistry  $registry  Hands the source over, guarded.
     * @param  PeopleImport  $people  Places people and households.
     * @param  MembershipImport  $memberships  Places memberships.
     * @param  MoneyImport  $money  Places invoices and payments.
     * @param  ImportLinks  $links  The link of the person a refresh is about.
     * @param  ImportComparison  $comparison  The comparison.
     * @param  ImportedChatAccounts  $chatAccounts  The chat transport of the source's chat accounts.
     * @param  Households  $households  The household of a person refreshed, whose payer's records come too.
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
        private MoneyImport $money,
        private ImportLinks $links,
        private ImportComparison $comparison,
        private ImportedChatAccounts $chatAccounts,
        private Households $households,
        private Repository $context,
        private LoggerInterface $log,
    ) {}

    /**
     * Work a queued run, if it is waiting and nobody else is working its source.
     *
     * @param  string  $runId  The run's public id.
     * @return ?ImportRunRecord The run as it ended; null when it was not this call's to work.
     */
    public function run(string $runId): ?ImportRunRecord
    {
        $run = $this->runs->find($runId);
        if ($run === null) {
            $this->log->warning('An import run to work is gone', ['importRunId' => $runId]);

            return null;
        }
        $lock = ImportRuns::RUN_LOCK.$run->providerId;
        if (! $this->locks->takeForSession($lock, self::RUN_LOCK_WAIT_SECONDS)) {
            $this->log->info('An import run was left: another worker works its source', ['importRunId' => $runId]);

            return null;
        }
        try {
            $running = $this->runs->markRunning($run);

            return $running === null ? null : $this->actors->actingAs($this->actorFor($running), fn (): ImportRunRecord => $this->work($running));
        } finally {
            $this->locks->releaseSession($lock);
        }
    }

    /**
     * Start a run and work it now, in this process: the run lock is taken first and the run is written
     * as running, so a run this process stops working is failed by the next start and never waits.
     *
     * @param  InstalledProvider  $provider  The import source.
     * @param  bool  $dryRun  Whether it writes nothing.
     * @param  ?Person  $person  The one person it brings up to date; null for a whole run.
     * @param  ?PublicId  $startedBy  Who started it; null for a run on a schedule.
     * @return ImportRunRecord|Refusal The run as it ended; a refusal with code `runInProgress` while
     *                                 another run of the source is in progress, or `unknownReference` for a
     *                                 provider that is not an import source in use.
     */
    public function runNow(InstalledProvider $provider, bool $dryRun, ?Person $person, ?PublicId $startedBy): ImportRunRecord|Refusal
    {
        if ($provider->recordId === null) {
            return ImportRuns::notASource();
        }
        $lock = ImportRuns::RUN_LOCK.$provider->recordId;
        if (! $this->locks->takeForSession($lock, 0.0)) {
            return ImportRuns::inProgress($provider);
        }
        try {
            $run = $this->runs->start($provider, $dryRun, $person, $startedBy, false);

            return $run instanceof Refusal ? $run : $this->actors->actingAs($this->actorFor($run), fn (): ImportRunRecord => $this->work($run));
        } finally {
            $this->locks->releaseSession($lock);
        }
    }

    /**
     * Work a running run, as the import, under its source's run lock.
     *
     * @param  ImportRunRecord  $run  The run.
     */
    private function work(ImportRunRecord $run): ImportRunRecord
    {
        $tally = new ImportTally;
        $provider = $this->runs->providerOf($run);
        $source = $provider === null ? null : $this->registry->importSource($provider);
        if ($provider === null || $provider->recordId === null || ! $source instanceof ImportSource) {
            $why = $source instanceof Refusal ? $source->message : 'Its import source is no longer installed.';

            return $this->runs->finish($run, $tally, [], $why);
        }
        $this->log->info('Import run started', ['importRunId' => $run->publicId->value, 'dryRun' => $run->dryRun]);
        $comparison = [];
        $failure = null;
        try {
            [$only, $people, $memberships, $invoices, $payments] = $this->read($run, $provider, $provider->recordId, $source);
            if ($run->dryRun) {
                $this->database->beginTransaction();
                try {
                    $comparison = $this->place($run, $provider, $provider->recordId, $only, $people, $memberships, $invoices, $payments, $tally);
                } finally {
                    $this->database->rollBack();
                }
            } else {
                $comparison = $this->place($run, $provider, $provider->recordId, $only, $people, $memberships, $invoices, $payments, $tally);
            }
        } catch (SourceRefused $refused) {
            $failure = 'The source refused a read: '.$refused->refusal->message;
            $this->log->warning('An import run failed: its source refused a read', ['importRunId' => $run->publicId->value, 'code' => $refused->refusal->code->value]);
        } catch (\Throwable $thrown) {
            $failure = 'It stopped on an unexpected failure ('.$thrown::class.').';
            $this->log->error('An import run failed', ['importRunId' => $run->publicId->value, 'error' => $thrown::class, 'detail' => DatabaseFailure::describe($thrown)]);
        }
        $ended = $this->runs->finish($run, $tally, $comparison, $failure);
        $this->log->info('Import run ended', ['importRunId' => $run->publicId->value, 'state' => $ended->state->value, 'made' => $ended->madeCount, 'changed' => $ended->changedCount, 'unchanged' => $ended->unchangedCount, 'unplaced' => $ended->unplacedCount, 'refused' => $ended->refusedCount]);

        return $ended;
    }

    /**
     * Read every record of the kinds the mirror holds that the source reads, kept to one person for a
     * refresh: the source's ids of the one person's records, or null for a whole run; the people; the
     * memberships; the invoices and the payments, each null where the source reads none.
     *
     * @param  ImportRunRecord  $run  The run.
     * @param  InstalledProvider  $provider  Its source, as installed.
     * @param  int  $providerId  Its source's provider record.
     * @param  ImportSource  $source  Its source, guarded.
     * @return array{0: ?list<string>, 1: list<ImportedRecord>, 2: list<ImportedRecord>, 3: ?list<ImportedRecord>, 4: ?list<ImportedRecord>}
     *
     * @throws SourceRefused When the source refuses a read, or a refresh names a person not from it.
     */
    private function read(ImportRunRecord $run, InstalledProvider $provider, int $providerId, ImportSource $source): array
    {
        $only = null;
        if ($run->personId !== null) {
            $person = $this->runs->personOf($run);
            // Every record of the source live-linked to the person, so one merged from two records is read from both (MIG-29).
            $only = $person === null ? [] : $this->links->personReferences($providerId, [$person->id]);
            if ($only === []) {
                throw new SourceRefused(new Refusal(RefusalCode::NotFound, 'This person did not come from this source.', 'No link from the source names the person.'));
            }
        }
        $wanted = $only === null ? null : $this->refreshedReferences($providerId, $only);
        $people = [];
        if ($provider->can(ImportKind::People->ability())) {
            $mine = $only === null ? null : array_fill_keys($only, true);
            $people = array_values(array_filter($this->every($source, ImportKind::People, $only), static fn (ImportedRecord $record): bool => $mine === null || isset($mine[$record->outsideId])));
        }
        $memberships = [];
        if ($provider->can(ImportKind::Memberships->ability())) {
            $holders = $wanted === null ? null : array_fill_keys($wanted, true);
            $memberships = array_values(array_filter($this->every($source, ImportKind::Memberships, $wanted), static fn (ImportedRecord $record): bool => $holders === null || isset($holders[ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE) ?? ''])));
        }

        // A person's invoices and payments are their own: a refresh reads those of the person refreshed alone.
        $payers = $only === null ? null : array_fill_keys($only, true);
        $ofPayers = static fn (ImportedRecord $record): bool => $payers === null || isset($payers[ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE) ?? '']);
        $invoices = $provider->can(ImportKind::Invoices->ability()) ? array_values(array_filter($this->every($source, ImportKind::Invoices, $only), $ofPayers)) : null;
        $payments = $provider->can(ImportKind::Payments->ability()) ? array_values(array_filter($this->every($source, ImportKind::Payments, $only), $ofPayers)) : null;

        return [$only, $people, $memberships, $invoices, $payments];
    }

    /**
     * The source's ids for the people whose membership records a refresh of one person reads (MIG-29,
     * R87): every record of the source linked to that person, so a person merged from two records keeps
     * both, and every record linked to the person who pays for the household they are in here, whose
     * records its membership's dates come from.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  list<string>  $personReferences  The source's ids for the records of the person refreshed.
     * @return list<string>
     */
    private function refreshedReferences(int $providerId, array $personReferences): array
    {
        $link = $this->links->find($providerId, ImportLinkKind::Person, $personReferences[0]);
        $person = $link === null ? null : Person::query()->whereKey($link->localId())->first();
        if ($person === null) {
            return $personReferences;
        }
        $household = $this->households->of($person);
        $people = $household === null ? [$person->id] : array_values(array_unique([$person->id, $household->payer_person_id]));

        return array_values(array_unique([...$personReferences, ...$this->links->personReferences($providerId, $people)]));
    }

    /**
     * The earliest first day of each person's membership records, by the source's id for the person: the
     * first day of a household's membership where that person pays for it.
     *
     * @param  list<ImportedRecord>  $memberships  The memberships read.
     * @return array<string, string>
     */
    private static function firstDays(array $memberships): array
    {
        $days = [];
        foreach ($memberships as $record) {
            $person = ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE);
            $day = ImportFields::day($record->fields, ImportFields::STARTS_ON);
            if ($person !== null && is_string($day) && (! isset($days[$person]) || $day < $days[$person])) {
                $days[$person] = $day;
            }
        }

        return $days;
    }

    /**
     * Place what was read, then compare.
     *
     * @param  ImportRunRecord  $run  The run.
     * @param  InstalledProvider  $provider  Its source, as installed.
     * @param  int  $providerId  Its source's provider record.
     * @param  ?list<string>  $only  The source's ids of the records of the one person of a refresh; null for a whole run.
     * @param  list<ImportedRecord>  $people  The people read.
     * @param  list<ImportedRecord>  $memberships  The memberships read.
     * @param  ?list<ImportedRecord>  $invoices  The invoices read; null where the source reads none.
     * @param  ?list<ImportedRecord>  $payments  The payments read; null where the source reads none.
     * @param  ImportTally  $tally  What the run does.
     * @return list<array{measure: string, source: int, here: int}> The comparison.
     */
    private function place(ImportRunRecord $run, InstalledProvider $provider, int $providerId, ?array $only, array $people, array $memberships, ?array $invoices, ?array $payments, ImportTally $tally): array
    {
        if ($provider->can(ImportKind::People->ability())) {
            $chatTransport = $this->chatAccounts->transportFor($provider->name());
            foreach ($people as $record) {
                $this->people->place($providerId, $record, $tally, $chatTransport);
            }
            $this->people->placeHouseholds($providerId, $tally, $only === null, $run->startedByPerson === null, self::firstDays($memberships));
        }
        if ($provider->can(ImportKind::Memberships->ability())) {
            $this->memberships->placeAll($providerId, $memberships, $this->memberships->planMap($provider->name()), $tally);
        }

        $money = $this->money->placeAll($providerId, $invoices, $payments, $tally);

        return [...$this->comparison->rows($providerId, $tally, $only === null), ...$this->money->comparisonRows($providerId, $money, $only === null)];
    }

    /**
     * Read every record of a kind, a page at a time, keeping the first record of each source id, since a
     * source paged by position can give one record twice when its records change during the read.
     *
     * @param  ImportSource  $source  The source, guarded.
     * @param  ImportKind  $kind  The kind.
     * @param  ?list<string>  $onlyPeople  The source's ids of the only people a refresh wants; null for every record.
     * @return list<ImportedRecord>
     *
     * @throws SourceRefused When the source refuses a read, or gives pages without end.
     */
    private function every(ImportSource $source, ImportKind $kind, ?array $onlyPeople = null): array
    {
        $records = [];
        $cursor = null;
        $pages = 0;
        do {
            $page = $source->read(new ImportRequest($kind, $cursor, null, self::PAGE, $onlyPeople));
            if ($page instanceof Refusal) {
                throw new SourceRefused($page);
            }
            foreach ($page->records as $record) {
                if ($record->kind === $kind) {
                    $records[$record->outsideId] ??= $record;
                }
            }
            $cursor = $page->nextCursor;
            $pages++;
        } while ($cursor !== null && $pages < self::MAXIMUM_PAGES);
        if ($cursor !== null) {
            throw new SourceRefused(new Refusal(RefusalCode::Unavailable, "The source gave more than {$pages} pages of {$kind->value}.", 'The source\'s pages did not come to an end.'));
        }

        return array_values($records);
    }

    /**
     * The actor of a run: the system, as the import, for the person who started it or, on a schedule,
     * for the person the scheduler acts for.
     *
     * @param  ImportRunRecord  $run  The run.
     */
    private function actorFor(ImportRunRecord $run): Actor
    {
        $requestId = $this->context->get(LogContextKey::RequestId->value);

        return new Actor(
            origin: ActorOrigin::Import,
            kind: ActorKind::System,
            credentialKind: CredentialKind::None,
            requestId: is_string($requestId) ? $requestId : null,
            forPersonId: $run->startedByPerson ?? $this->actors->current()?->forPersonId,
            cause: 'importRun:'.$run->publicId->value,
        );
    }
}
