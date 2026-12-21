<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Capabilities\ImportRequest;
use App\Contracts\Capabilities\ImportSourceInterface;
use App\Contracts\NamedLock;
use App\Contracts\People\HouseholdRepository;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CredentialType;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportRunType;
use App\Enums\Integrations\ImportSourceAbility;
use App\Enums\Integrations\ImportType;
use App\Enums\LogContextKey;
use App\Models\People\Person;
use App\Services\Integrations\PluginRegistry;
use App\Support\Audit\Actor;
use App\Support\Database\DatabaseFailure;
use App\Support\Imports\ImportedInvoice;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportOutlines;
use App\Support\Imports\ImportRunRecord;
use App\Support\Imports\ImportSessionsRead;
use App\Support\Imports\ImportTally;
use App\Support\Imports\ImportTimeLimit;
use App\Support\Imports\ReadPause;
use App\Support\Imports\RunOutOfTime;
use App\Support\Imports\SourceRefused;
use App\Support\Integrations\InstalledPlugin;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Log\Context\Repository;
use Psr\Clock\ClockInterface;
use Psr\Log\LoggerInterface;

/**
 * Works one import run (docs/design.md MIG-2, MIG-3, MIG-6, MIG-22, MIG-29, R86): it knows no product.
 * It first reads, through the registry's guard, every record of each type the mirror holds that the
 * source declares it reads (people, and the households they name; then memberships; then, for a whole
 * run, the groups people are in and the source's plans; then invoices and payments; then, for a whole run, sessions), a page at a time and outside any transaction, keeping one record for each source id. Only
 * then does it place them, through {@see PeopleImport}, {@see PlanImport} and {@see MembershipImport}, {@see ImportedLegacySubscriptions},
 * {@see ImportedCertifications}, {@see ImportedSignatures}, {@see ImportedOrientation}, {@see SessionImport}, {@see MoneyImport} and, last, {@see ImportedTerms},
 * and end the run with its counts, what it could not place and its comparison; a run that wrote and made
 * plans or certifications then tells the Membership role ({@see ImportRecordsMadeNotices}). So the calls to
 * the source, which are paced and take minutes, hold no transaction and no lock on a record.
 *
 * Everything it writes is written as the import: the actor's origin is the import, so the announcer
 * writes no hook for it (MIG-22), and the memberships writer lets it write what the source bills and
 * nothing else (MIG-14, MIG-25). The actor is for the person who started the run or, for a run on a
 * schedule, the person the scheduler acts for (AUD-4). What the import brings is kept as a record and
 * acted on by nobody; code that acts on a derived state checks its own starting point (MIG-23). A dry run
 * places everything inside one transaction that it then rolls back, so it writes nothing but the run's
 * own rows and reports what a real run would do; that transaction lasts as long as the placing, never
 * the reading.
 *
 * A run is of one of two types (MIG-6). A full run reads every record the source gives of each type, lists
 * what is here that the source no longer gives, and ends with the comparison; it is never given a moment,
 * whatever the source declares. An incremental run reads what changed at the source since the moment its
 * start worked out, the start of the newest finished run that wrote what it read less
 * {@see CHANGED_SINCE_MARGIN}: the people and memberships changed since, the invoices and payments made
 * since, then each payer named among those documents, as a person, as memberships and, where placed here,
 * by every document whole, and the groups and the sessions as a full run reads them. It places what it read
 * as a full run does but for what needs the whole source: it changes no payer of a household it knows,
 * rebuilds the past terms only of a payer whose documents it read whole, reads no payment company's record,
 * lists nothing as gone and makes no comparison.
 *
 * A full run of a source that gives outlines ({@see ImportSourceAbility::ReadsOutlines}) reads its people
 * and memberships whole and its invoices and payments as outlines, whole. Then it reads in full, by the people who pay, only the payers placed here who
 * have a document that is new here or changed at the source ({@see ImportedDocuments}), those whose
 * membership is in force first, a few payers at a time and each payer's documents whole, for
 * {@see FULL_READ_SHARE} of the run's time limit; it always reads one group, so every run brings some.
 * What is left waits for the runs that follow, and nothing is kept between runs but what was brought and
 * what {@see ImportedDocuments} keeps. A voided invoice is handled from its outline, and the documents of
 * a payer not placed here are listed from theirs. So the first bring of a large source takes several runs,
 * and a run that finds nothing new reads no document in full.
 *
 * Sessions are read the same way, after the money, by a whole run alone and only once a link can name an
 * session: from a source that gives outlines, every session as an outline, then in full, by the source's ids,
 * {@see FULL_READ_EVENTS} at a time, those that need it ({@see SessionImport::toReadInFull()}): the ones not
 * ended first, by their start, then the ended ones, newest first; the first group always, and the next ones
 * while the run is inside {@see FULL_READ_SHARE} of its time limit. An outline that gives no end is never
 * read in full. A source that gives no outline is read for every session in full.
 *
 * The pages of a type are read to their end however many there are: a source that gives a cursor it gave
 * before in the same read is endless, and the run fails. A page the source refuses as unavailable is asked
 * for again, after a wait, up to {@see UNAVAILABLE_TRIES} times, before the run fails. Before each page,
 * and before each wait to ask again, the run checks that one more call to its source, at the most one call
 * to a plugin may take, still ends inside the run's time limit, counted from when its worker began it: the
 * queue stops a worker at that limit wherever it is, and a run stopped so never records how it ended.
 * Where it would not, the run stops there and fails with a sentence that says it ran out of time, the type
 * it was reading and how many of each type it had read ({@see ImportTimeLimit}); nothing is placed yet, so
 * it changes nothing. A refresh of one person is the same run, kept to the records of that person and their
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

    /**
     * How long before the newest finished run that wrote what it read began an incremental run reads the
     * changes since, so a record the source changed while that run read, or that the source dates by a clock
     * of its own, is read again.
     */
    public const string CHANGED_SINCE_MARGIN = '-1 day';

    /** How long a worker waits for the run lock, held for a moment by a start that checks for stale runs. */
    public const float RUN_LOCK_WAIT_SECONDS = 5.0;

    /**
     * The share of a run's time limit, counted from when it starts to read, after which it reads no more
     * payers' documents in full, so the rest of the limit is left for placing what it read.
     */
    public const float FULL_READ_SHARE = 0.5;

    /** How many payers' documents are read in full at a time, from a source that gives outlines. */
    public const int FULL_READ_PAYERS = 25;

    /** How many sessions are read in full at a time, from a source that gives outlines. */
    public const int FULL_READ_EVENTS = 25;

    /** How many times a page the source refused as unavailable is asked for again before the run fails. */
    public const int UNAVAILABLE_TRIES = 4;

    /** How long it waits before it asks again for a page refused as unavailable, in seconds, times the try. */
    public const int UNAVAILABLE_WAIT_SECONDS = 20;

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction a dry run rolls back. Its default connection is asked at each call.
     * @param  ActorContext  $actors  Sets the import as the actor.
     * @param  NamedLock  $locks  The run lock.
     * @param  ImportRuns  $runs  The runs.
     * @param  PluginRegistry  $registry  Hands the source over, guarded.
     * @param  PeopleImport  $people  Places people and households.
     * @param  MembershipImport  $memberships  Places memberships.
     * @param  PlanImport  $plans  Maps the source's plans to plans here, and makes those nothing names.
     * @param  ImportRecordsMadeNotices  $recordsMade  Tells the Membership role what a run made.
     * @param  MoneyImport  $money  Places invoices and payments.
     * @param  ImportedTerms  $terms  Rebuilds the memberships' past terms, after the money.
     * @param  ImportLinks  $links  The link of the person a refresh is about.
     * @param  ImportComparison  $comparison  The comparison.
     * @param  ImportedChatAccounts  $chatAccounts  The chat transport of the source's chat accounts.
     * @param  ImportedLegacySubscriptions  $legacySubscriptions  Records the subscriptions the people's records name.
     * @param  ImportedCertifications  $certifications  Grants the certifications the people's groups stand for.
     * @param  ImportedSignatures  $signatures  Records the signatures the people's records name.
     * @param  ImportedOrientation  $orientation  Records the orientation as completed for the members placed.
     * @param  SessionImport  $sessionImport  Places sessions.
     * @param  HouseholdRepository  $households  The household of a person refreshed, whose payer's records come too.
     * @param  ImportedDocuments  $documents  What was read in full before, from a source that gives outlines.
     * @param  ReadPause  $pause  The wait before a page refused as unavailable is asked for again.
     * @param  ClockInterface  $clock  How long the run has read.
     * @param  Repository  $context  Laravel's Context: the request id the run was started under.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ActorContext $actors,
        private NamedLock $locks,
        private ImportRuns $runs,
        private PluginRegistry $registry,
        private PeopleImport $people,
        private MembershipImport $memberships,
        private PlanImport $plans,
        private ImportRecordsMadeNotices $recordsMade,
        private MoneyImport $money,
        private ImportedTerms $terms,
        private ImportLinks $links,
        private ImportComparison $comparison,
        private ImportedChatAccounts $chatAccounts,
        private ImportedLegacySubscriptions $legacySubscriptions,
        private ImportedCertifications $certifications,
        private SessionImport $sessionImport,
        private ImportedSignatures $signatures,
        private ImportedOrientation $orientation,
        private HouseholdRepository $households,
        private ImportedDocuments $documents,
        private ReadPause $pause,
        private ClockInterface $clock,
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
        $began = $this->clock->now();
        $run = $this->runs->find($runId);
        if ($run === null) {
            $this->log->warning('An import run to work is gone', ['importRunId' => $runId]);

            return null;
        }
        $lock = ImportRuns::RUN_LOCK.$run->pluginId;
        if (! $this->locks->acquireForSession($lock, self::RUN_LOCK_WAIT_SECONDS)) {
            $this->log->info('An import run was left: another worker works its source', ['importRunId' => $runId]);

            return null;
        }
        try {
            $running = $this->runs->markRunning($run);

            return $running === null ? null : $this->actors->actingAs($this->actorFor($running), fn (): ImportRunRecord => $this->work($running, $began));
        } finally {
            $this->locks->releaseForSession($lock);
        }
    }

    /**
     * Start a run and work it now, in this process: the run lock is taken first and the run is written
     * as running, so a run this process stops working is failed by the next start and never waits.
     *
     * @param  InstalledPlugin  $plugin  The import source.
     * @param  bool  $dryRun  Whether it writes nothing.
     * @param  ?Person  $person  The one person it brings up to date; null for a whole run.
     * @param  ?PublicId  $startedBy  Who started it; null for a run on a schedule.
     * @param  ImportRunType  $type  A full run, unless told otherwise.
     * @return ImportRunRecord|Refusal The run as it ended; a refusal with code `runInProgress` while
     *                                 another run of the source is in progress, `fullRunNeeded` for an
     *                                 incremental run before any full run of the source finished for real,
     *                                 or `unknownReference` for a plugin that is not an import source in use.
     */
    public function runNow(InstalledPlugin $plugin, bool $dryRun, ?Person $person, ?PublicId $startedBy, ImportRunType $type = ImportRunType::Full): ImportRunRecord|Refusal
    {
        if ($plugin->recordId === null) {
            return ImportRuns::notASource();
        }
        $began = $this->clock->now();
        $lock = ImportRuns::RUN_LOCK.$plugin->recordId;
        if (! $this->locks->acquireForSession($lock, 0.0)) {
            return ImportRuns::inProgress($plugin);
        }
        try {
            $run = $this->runs->start($plugin, $dryRun, $person, $startedBy, false, type: $type);

            return $run instanceof Refusal ? $run : $this->actors->actingAs($this->actorFor($run), fn (): ImportRunRecord => $this->work($run, $began));
        } finally {
            $this->locks->releaseForSession($lock);
        }
    }

    /**
     * Work a running run, as the import, under its source's run lock.
     *
     * @param  ImportRunRecord  $run  The run.
     * @param  \DateTimeImmutable  $began  When its worker began it, from which its time limit counts.
     */
    private function work(ImportRunRecord $run, \DateTimeImmutable $began): ImportRunRecord
    {
        $tally = new ImportTally;
        $plugin = $this->runs->pluginOf($run);
        $source = $plugin === null ? null : $this->registry->importSource($plugin);
        if ($plugin === null || $plugin->recordId === null || ! $source instanceof ImportSourceInterface) {
            $why = $source instanceof Refusal ? $source->message : 'Its import source is no longer installed.';

            return $this->runs->finish($run, $tally, [], $why);
        }
        $this->log->info('Import run started', ['importRunId' => $run->publicId->value, 'dryRun' => $run->dryRun, 'type' => $run->type->value]);
        $comparison = [];
        $failure = null;
        try {
            $time = new ImportTimeLimit($this->clock, $began, $this->runs->runSeconds(), $this->runs->callSeconds());
            [$only, $people, $memberships, $invoices, $payments, $paymentsWhole, $outlines, $groups, $sessions, $providerPayments, $termsOutlines, $plans] = $run->incremental() && $run->personId === null
                ? $this->readChanges($run, $plugin, $plugin->recordId, $source, $time, $tally)
                : $this->read($run, $plugin, $plugin->recordId, $source, $time, $tally);
            if ($run->dryRun) {
                $this->connections->connection()->beginTransaction();
                try {
                    $comparison = $this->place($run, $plugin, $plugin->recordId, $only, $people, $memberships, $invoices, $payments, $paymentsWhole, $outlines, $groups, $sessions, $providerPayments, $termsOutlines, $plans, $tally);
                } finally {
                    $this->connections->connection()->rollBack();
                }
            } else {
                $comparison = $this->place($run, $plugin, $plugin->recordId, $only, $people, $memberships, $invoices, $payments, $paymentsWhole, $outlines, $groups, $sessions, $providerPayments, $termsOutlines, $plans, $tally);
            }
        } catch (RunOutOfTime $late) {
            $failure = $late->getMessage();
            $this->log->warning('An import run timed out', ['importRunId' => $run->publicId->value]);
        } catch (SourceRefused $refused) {
            $failure = 'The source refused a read: '.$refused->refusal->message;
            $this->log->error('An import run failed: its source refused a read', ['importRunId' => $run->publicId->value, 'code' => $refused->refusal->code->value]);
        } catch (\Throwable $thrown) {
            $failure = 'It stopped on an unexpected failure ('.$thrown::class.').';
            $this->log->error('An import run failed', ['importRunId' => $run->publicId->value, 'error' => $thrown::class, 'detail' => DatabaseFailure::describe($thrown)]);
        }
        $ended = $this->runs->finish($run, $tally, $comparison, $failure);
        // Told once the run is recorded, so its page is there to follow the link to, whatever its end: each plan and
        // certification is made in a transaction of its own, so a run that failed after making some leaves them made,
        // and no later run makes them again to tell of them. A dry run tells nobody.
        $this->recordsMade->tell($ended, $plugin, $tally->made());
        $this->log->info('Import run ended', ['importRunId' => $run->publicId->value, 'type' => $run->type->value, 'state' => $ended->state->value, 'made' => $ended->madeCount, 'changed' => $ended->changedCount, 'unchanged' => $ended->unchangedCount, 'unplaced' => $ended->unplacedCount, 'refused' => $ended->refusedCount]);

        return $ended;
    }

    /**
     * Read every record of the types the mirror holds that the source reads, for a full run, kept to one
     * person for a refresh: the source's ids of the one person's records, or null for a whole run; the
     * people; the memberships; the invoices and the payments read in full, each null where the source reads
     * none; whether every payment was read, which a full run always does; for a whole run of a source that
     * gives outlines, the outlines, or null; for a whole run of a source that reads groups, its groups, or
     * none; for a whole run of a source that reads sessions, what was read of them, or null; for a whole run
     * of a source that reads memberships, the payment company's record of the legacy subscriptions'
     * payments ({@see ImportedTerms::readProviderPayments()}), or null; the outlines again, which say whose
     * past terms wait; and for a whole run of a source that reads plans, its plans, or none.
     *
     * @param  ImportRunRecord  $run  The run.
     * @param  InstalledPlugin  $plugin  Its source, as installed.
     * @param  int  $pluginId  Its source's plugin record.
     * @param  ImportSourceInterface  $source  Its source, guarded.
     * @param  ImportTimeLimit  $time  The run's time limit.
     * @param  ImportTally  $tally  What the run has done: why the source left its groups unread, where it says.
     * @return array{0: ?list<string>, 1: list<ImportedRecord>, 2: list<ImportedRecord>, 3: ?list<ImportedRecord>, 4: ?list<ImportedRecord>, 5: bool, 6: ?ImportOutlines, 7: list<ImportedRecord>, 8: ?ImportSessionsRead, 9: ?array<int, array<string, array<string, string>>|string>, 10: ?ImportOutlines, 11: list<ImportedRecord>}
     *
     * @throws SourceRefused When the source refuses a read, or a refresh names a person not from it.
     * @throws RunOutOfTime When the run comes near its time limit.
     */
    private function read(ImportRunRecord $run, InstalledPlugin $plugin, int $pluginId, ImportSourceInterface $source, ImportTimeLimit $time, ImportTally $tally): array
    {
        $started = $this->clock->now();
        $only = null;
        if ($run->personId !== null) {
            $person = $this->runs->personOf($run);
            // Every record of the source live-linked to the person, so one merged from two records is read from both (MIG-29).
            $only = $person === null ? [] : $this->links->personReferences($pluginId, [$person->id]);
            if ($only === []) {
                throw new SourceRefused(new Refusal(RefusalCode::NotFound, 'This person did not come from this source.', 'No link from the source names the person.'));
            }
        }
        $wanted = $only === null ? null : $this->refreshedReferences($pluginId, $only);
        $people = [];
        if ($plugin->can(ImportType::People->ability())) {
            $mine = $only === null ? null : array_fill_keys($only, true);
            $people = array_values(array_filter($this->every($time, $source, ImportType::People, $only), static fn (ImportedRecord $record): bool => $mine === null || isset($mine[$record->externalId])));
        }
        $memberships = [];
        if ($plugin->can(ImportType::Memberships->ability())) {
            $holders = $wanted === null ? null : array_fill_keys($wanted, true);
            $memberships = array_values(array_filter($this->every($time, $source, ImportType::Memberships, $wanted), static fn (ImportedRecord $record): bool => $holders === null || isset($holders[ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE) ?? ''])));
        }
        // A refresh needs no group's name: its person's record says which groups they are in, and it compares by type alone.
        $groups = $only === null ? $this->groups($time, $plugin, $source, $tally) : [];
        // A refresh needs no plan of the source: its memberships' plans are found by the map and the links.
        $plans = $only === null && $plugin->can(ImportType::Plans->ability()) ? $this->every($time, $source, ImportType::Plans) : [];

        if ($only === null && $plugin->can(ImportSourceAbility::ReadsOutlines) && $this->documents->ready()) {
            [$invoices, $payments, $outlines] = $this->readByOutlines($plugin, $pluginId, $source, $memberships, $started, $time);

            return [null, $people, $memberships, $invoices, $payments, true, $outlines, $groups, $this->readSessions($plugin, $pluginId, $source, $started, $time), $this->listProviderPayments($plugin, $time), $outlines, $plans];
        }

        // A person's invoices and payments are their own: a refresh reads those of the person refreshed alone.
        $payers = $only === null ? null : array_fill_keys($only, true);
        $ofPayers = static fn (ImportedRecord $record): bool => $payers === null || isset($payers[ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE) ?? '']);
        $invoices = $plugin->can(ImportType::Invoices->ability()) ? array_values(array_filter($this->every($time, $source, ImportType::Invoices, $only), $ofPayers)) : null;
        $payments = $plugin->can(ImportType::Payments->ability()) ? array_values(array_filter($this->every($time, $source, ImportType::Payments, $only), $ofPayers)) : null;

        $sessions = $only === null ? $this->readSessions($plugin, $pluginId, $source, $started, $time) : null;

        return [$only, $people, $memberships, $invoices, $payments, true, null, $groups, $sessions, $only === null ? $this->listProviderPayments($plugin, $time) : null, null, $plans];
    }

    /**
     * Read what changed at the source since an incremental run's moment (MIG-6), in the shape
     * {@see read()} answers, with nothing kept to one person: the groups and the plans, whole where the
     * source reads them;
     * the invoices and payments made since, as outlines where the source gives them; the people and the
     * memberships changed since, and those of each payer named among the documents; the documents of each
     * of those payers placed here, whole, a group at a time, with no share of the time limit set aside, so
     * a run that cannot read them all runs out of time and fails and the next reads them again from the
     * same moment; and the sessions as {@see readSessions()} reads them, from the outlines changed since. No
     * payment company's record is read. Where what is read in full is not kept ({@see ImportedDocuments}),
     * the documents made since are read in full and no payer is read whole, so no past terms are rebuilt.
     * The moment is sent only to a source that reads what changed since one; another is read whole, so an
     * incremental run of such a source reads the whole source and then every payer's documents whole, with
     * no share of the time limit set aside: the schedule is not for such a source.
     *
     * @param  ImportRunRecord  $run  The run, incremental.
     * @param  InstalledPlugin  $plugin  Its source, as installed.
     * @param  int  $pluginId  Its source's plugin record.
     * @param  ImportSourceInterface  $source  Its source, guarded.
     * @param  ImportTimeLimit  $time  The run's time limit.
     * @param  ImportTally  $tally  What the run has done: why the source left its groups unread, where it says.
     * @return array{0: null, 1: list<ImportedRecord>, 2: list<ImportedRecord>, 3: ?list<ImportedRecord>, 4: ?list<ImportedRecord>, 5: false, 6: ?ImportOutlines, 7: list<ImportedRecord>, 8: ?ImportSessionsRead, 9: null, 10: ImportOutlines, 11: list<ImportedRecord>}
     *
     * @throws SourceRefused When the source refuses a read.
     * @throws RunOutOfTime When the run comes near its time limit.
     */
    private function readChanges(ImportRunRecord $run, InstalledPlugin $plugin, int $pluginId, ImportSourceInterface $source, ImportTimeLimit $time, ImportTally $tally): array
    {
        $started = $this->clock->now();
        $since = $plugin->can(ImportSourceAbility::ReadsChangesSince) ? $run->changedSince : null;
        $groups = $this->groups($time, $plugin, $source, $tally, $since);
        // The plans are read whole: a level the run does not see would have its memberships listed as not placed.
        $plans = $plugin->can(ImportType::Plans->ability()) ? $this->every($time, $source, ImportType::Plans) : [];
        $readsInvoices = $plugin->can(ImportType::Invoices->ability());
        $readsPayments = $plugin->can(ImportType::Payments->ability());
        $kept = $this->documents->ready();
        $outlined = $kept && $plugin->can(ImportSourceAbility::ReadsOutlines);
        $made = [
            ImportType::Invoices->value => $readsInvoices ? $this->every($time, $source, ImportType::Invoices, null, $since, $outlined) : [],
            ImportType::Payments->value => $readsPayments ? $this->every($time, $source, ImportType::Payments, null, $since, $outlined) : [],
        ];
        $named = [];
        foreach ([...$made[ImportType::Invoices->value], ...$made[ImportType::Payments->value]] as $record) {
            $payer = ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE);
            if ($payer !== null) {
                $named[$payer] = true;
            }
        }
        $payers = array_map(strval(...), array_keys($named));

        $people = $plugin->can(ImportType::People->ability()) ? $this->changedAndPayers($time, $source, ImportType::People, $since, $payers) : [];
        $memberships = $plugin->can(ImportType::Memberships->ability()) ? $this->changedAndPayers($time, $source, ImportType::Memberships, $since, $payers) : [];

        $invoices = $readsInvoices && ! $outlined ? self::byId($made[ImportType::Invoices->value]) : [];
        $payments = $readsPayments && ! $outlined ? self::byId($made[ImportType::Payments->value]) : [];
        $read = [];
        if ($kept) {
            $placed = $this->documents->placedPeople($pluginId, $payers);
            $read = array_values(array_filter($payers, static fn (string $payer): bool => isset($placed[$payer])));
            foreach (array_chunk($read, self::FULL_READ_PAYERS) as $chunk) {
                $mine = array_fill_keys($chunk, true);
                $ofGroup = static fn (ImportedRecord $record): bool => isset($mine[ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE) ?? '']);
                foreach ($readsInvoices ? array_filter($this->every($time, $source, ImportType::Invoices, $chunk), $ofGroup) : [] as $record) {
                    $invoices[$record->externalId] = $record;
                }
                foreach ($readsPayments ? array_filter($this->every($time, $source, ImportType::Payments, $chunk), $ofGroup) : [] as $record) {
                    $payments[$record->externalId] = $record;
                }
            }
        }
        $readPayers = array_fill_keys($read, true);
        $waiting = [];
        foreach ($made as $typeValue => $records) {
            foreach ($records as $record) {
                if (! isset($readPayers[ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE) ?? ''])) {
                    $waiting[ImportedDocuments::key(ImportType::from($typeValue), $record->externalId)] = true;
                }
            }
        }
        $outlines = new ImportOutlines($made[ImportType::Invoices->value], $made[ImportType::Payments->value], $waiting, false, $readPayers);
        $this->log->info('An incremental import run read what changed', ['pluginId' => $pluginId, 'people' => count($people), 'memberships' => count($memberships), 'payers' => count($read)]);

        return [
            null,
            $people,
            $memberships,
            $readsInvoices ? array_values($invoices) : null,
            $readsPayments ? array_values($payments) : null,
            false,
            $outlined ? $outlines : null,
            $groups,
            $this->readSessions($plugin, $pluginId, $source, $started, $time, $since),
            null,
            $outlines,
            $plans,
        ];
    }

    /**
     * Read the source's groups, where it reads them, and note in the tally why it gave none where its own
     * settings leave them unread.
     *
     * @param  ImportTimeLimit  $time  The run's time limit.
     * @param  InstalledPlugin  $plugin  The source, as installed.
     * @param  ImportSourceInterface  $source  The source, guarded.
     * @param  ImportTally  $tally  What the run has done.
     * @param  ?\DateTimeImmutable  $since  The moment an incremental run sends, which a source may answer whole; null for every group.
     * @return list<ImportedRecord>
     *
     * @throws SourceRefused When the source refuses a read.
     * @throws RunOutOfTime When the run comes near its time limit.
     */
    private function groups(ImportTimeLimit $time, InstalledPlugin $plugin, ImportSourceInterface $source, ImportTally $tally, ?\DateTimeImmutable $since = null): array
    {
        if (! $plugin->can(ImportType::Groups->ability())) {
            return [];
        }
        $unread = null;
        $groups = $this->every($time, $source, ImportType::Groups, null, $since, unread: $unread);
        if ($unread !== null) {
            $tally->groupsUnread($unread);
        }

        return $groups;
    }

    /**
     * Read the records of a type changed since a moment, and those of some payers by their ids, as one
     * list that keeps the first record of each source id.
     *
     * @param  ImportTimeLimit  $time  The run's time limit.
     * @param  ImportSourceInterface  $source  The source, guarded.
     * @param  ImportType  $type  People or memberships.
     * @param  ?\DateTimeImmutable  $since  The moment; null for a source that reads only whole.
     * @param  list<string>  $payers  The source's ids of the payers to read as well.
     * @return list<ImportedRecord>
     *
     * @throws SourceRefused When the source refuses a read.
     * @throws RunOutOfTime When the run comes near its time limit.
     */
    private function changedAndPayers(ImportTimeLimit $time, ImportSourceInterface $source, ImportType $type, ?\DateTimeImmutable $since, array $payers): array
    {
        $records = self::byId($this->every($time, $source, $type, null, $since));
        if ($payers === []) {
            return array_values($records);
        }
        $mine = array_fill_keys($payers, true);
        foreach ($this->every($time, $source, $type, $payers) as $record) {
            $holder = $type === ImportType::People ? $record->externalId : (ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE) ?? '');
            if (isset($mine[$holder])) {
                $records[$record->externalId] ??= $record;
            }
        }

        return array_values($records);
    }

    /**
     * Records by their source id, the first of each kept.
     *
     * @param  list<ImportedRecord>  $records  The records.
     * @return array<string, ImportedRecord>
     */
    private static function byId(array $records): array
    {
        $byId = [];
        foreach ($records as $record) {
            $byId[$record->externalId] ??= $record;
        }

        return $byId;
    }

    /**
     * The payment company's record of the legacy subscriptions' payments, for a whole run of a source that
     * reads memberships, whose past terms it rebuilds; null for a source that reads none.
     *
     * @param  InstalledPlugin  $plugin  The source, as installed.
     * @param  ImportTimeLimit  $time  The run's time limit.
     * @return ?array<int, array<string, array<string, string>>|string>
     *
     * @throws RunOutOfTime When the run comes near its time limit.
     */
    private function listProviderPayments(InstalledPlugin $plugin, ImportTimeLimit $time): ?array
    {
        return $plugin->can(ImportType::Memberships->ability()) ? $this->terms->readProviderPayments($time) : null;
    }

    /**
     * Read a source's events, for a whole run, once a link can name a session: from a source that gives
     * outlines, every session as an outline, then in full those that need it, in the order
     * {@see SessionImport::toReadInFull()} gives them, {@see FULL_READ_EVENTS} at a time, the first group
     * always and the next ones while the run is inside {@see FULL_READ_SHARE} of its time limit; from one
     * that gives none, every session in full. Null where the source reads no sessions or a link cannot name one.
     *
     * @param  InstalledPlugin  $plugin  The source, as installed.
     * @param  int  $pluginId  Its plugin record.
     * @param  ImportSourceInterface  $source  The source, guarded.
     * @param  \DateTimeImmutable  $started  When the run began to read.
     * @param  ImportTimeLimit  $time  The run's time limit.
     * @param  ?\DateTimeImmutable  $since  For an incremental run, the moment the outlines are asked for changes since,
     *                                      which a source may answer whole; null for every session.
     *
     * @throws SourceRefused When the source refuses a read.
     * @throws RunOutOfTime When the run comes near its time limit.
     */
    private function readSessions(InstalledPlugin $plugin, int $pluginId, ImportSourceInterface $source, \DateTimeImmutable $started, ImportTimeLimit $time, ?\DateTimeImmutable $since = null): ?ImportSessionsRead
    {
        if (! $plugin->can(ImportType::Events->ability()) || ! $this->sessionImport->ready()) {
            return null;
        }
        if (! $plugin->can(ImportSourceAbility::ReadsOutlines) || ! $this->documents->ready()) {
            $whole = $this->every($time, $source, ImportType::Events);
            $full = [];
            foreach ($whole as $record) {
                $full[$record->externalId] = $record;
            }

            return new ImportSessionsRead($whole, $full, [], false, $started);
        }
        $listed = $this->every($time, $source, ImportType::Events, null, $since, true);
        $wanted = $this->sessionImport->toReadInFull($pluginId, $listed, $started);
        $share = $this->runs->runSeconds() * self::FULL_READ_SHARE;
        $full = [];
        $waiting = array_fill_keys($wanted, true);
        foreach (array_chunk($wanted, self::FULL_READ_EVENTS) as $group => $chunk) {
            if ($group > 0 && self::secondsBetween($started, $this->clock->now()) >= $share) {
                break;
            }
            $mine = array_fill_keys($chunk, true);
            foreach ($this->every($time, $source, ImportType::Events, null, null, false, $chunk) as $record) {
                if (isset($mine[$record->externalId])) {
                    $full[$record->externalId] = $record;
                    unset($waiting[$record->externalId]);
                }
            }
        }
        $this->log->info('An import run read events in full', ['pluginId' => $pluginId, 'read' => count($full), 'left' => count($waiting)]);

        return new ImportSessionsRead($listed, $full, $waiting, true, $started);
    }

    /**
     * Read a source that gives outlines, for a whole run: every invoice and payment as an outline, then in
     * full the documents of the payers placed here who have one new here or changed at the source, the
     * payers whose membership is in force first, a group at a time, for {@see FULL_READ_SHARE} of the run's
     * time limit and at least one group. Each payer's documents are kept whole: a group read is kept for
     * every payer in it. The invoices and payments read in full, each null where the source reads none,
     * and the outlines with what waits for a later read.
     *
     * @param  InstalledPlugin  $plugin  The source, as installed.
     * @param  int  $pluginId  Its plugin record.
     * @param  ImportSourceInterface  $source  The source, guarded.
     * @param  list<ImportedRecord>  $memberships  The memberships read, whose holders in force come first.
     * @param  \DateTimeImmutable  $started  When the run began to read.
     * @param  ImportTimeLimit  $time  The run's time limit.
     * @return array{0: ?list<ImportedRecord>, 1: ?list<ImportedRecord>, 2: ImportOutlines}
     *
     * @throws SourceRefused When the source refuses a read.
     * @throws RunOutOfTime When the run comes near its time limit.
     */
    private function readByOutlines(InstalledPlugin $plugin, int $pluginId, ImportSourceInterface $source, array $memberships, \DateTimeImmutable $started, ImportTimeLimit $time): array
    {
        $readsInvoices = $plugin->can(ImportType::Invoices->ability());
        $readsPayments = $plugin->can(ImportType::Payments->ability());
        $outlines = [
            ImportType::Invoices->value => $readsInvoices ? $this->every($time, $source, ImportType::Invoices, null, null, true) : [],
            ImportType::Payments->value => $readsPayments ? $this->every($time, $source, ImportType::Payments, null, null, true) : [],
        ];
        $kept = $this->documents->keptOf($pluginId);
        $waiting = [];
        $wanted = [];
        foreach ($outlines as $typeValue => $records) {
            $type = ImportType::from($typeValue);
            foreach ($records as $record) {
                if ($type === ImportType::Invoices && ImportedInvoice::voidedIn($record)) {
                    continue;
                }
                $key = ImportedDocuments::key($type, $record->externalId);
                $moment = ImportedDocuments::momentOf($record->changedAt);
                if ($moment !== null && array_key_exists($key, $kept) && $kept[$key] === $moment) {
                    continue;
                }
                $waiting[$key] = true;
                $payer = ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE);
                if ($payer !== null) {
                    $wanted[$payer] = true;
                }
            }
        }
        $placed = $this->documents->placedPeople($pluginId, array_map(strval(...), array_keys($wanted)));
        $inForce = [];
        foreach ($memberships as $record) {
            $holder = ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE);
            if ($holder !== null && ($record->fields[ImportFields::IN_FORCE] ?? null) !== false) {
                $inForce[$holder] = true;
            }
        }
        $payers = array_values(array_filter(array_map(strval(...), array_keys($wanted)), static fn (string $payer): bool => isset($placed[$payer])));
        $payers = [...array_values(array_filter($payers, static fn (string $payer): bool => isset($inForce[$payer]))), ...array_values(array_filter($payers, static fn (string $payer): bool => ! isset($inForce[$payer])))];
        $share = $this->runs->runSeconds() * self::FULL_READ_SHARE;
        $invoices = [];
        $payments = [];
        $readPayers = 0;
        foreach (array_chunk($payers, self::FULL_READ_PAYERS) as $group => $chunk) {
            if ($group > 0 && self::secondsBetween($started, $this->clock->now()) >= $share) {
                break;
            }
            $readPayers += count($chunk);
            $mine = array_fill_keys($chunk, true);
            $ofGroup = static fn (ImportedRecord $record): bool => isset($mine[ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE) ?? '']);
            $read = [
                ImportType::Invoices->value => $readsInvoices ? array_filter($this->every($time, $source, ImportType::Invoices, $chunk), $ofGroup) : [],
                ImportType::Payments->value => $readsPayments ? array_filter($this->every($time, $source, ImportType::Payments, $chunk), $ofGroup) : [],
            ];
            foreach ($read[ImportType::Invoices->value] as $record) {
                $invoices[$record->externalId] = $record;
                unset($waiting[ImportedDocuments::key(ImportType::Invoices, $record->externalId)]);
            }
            foreach ($read[ImportType::Payments->value] as $record) {
                $payments[$record->externalId] = $record;
                unset($waiting[ImportedDocuments::key(ImportType::Payments, $record->externalId)]);
            }
        }

        $this->log->info('An import run read payers in full', ['pluginId' => $pluginId, 'read' => $readPayers, 'left' => count($payers) - $readPayers]);

        return [
            $readsInvoices ? array_values($invoices) : null,
            $readsPayments ? array_values($payments) : null,
            new ImportOutlines($outlines[ImportType::Invoices->value], $outlines[ImportType::Payments->value], $waiting),
        ];
    }

    /**
     * The seconds from one moment to a later one.
     *
     * @param  \DateTimeImmutable  $from  The first.
     * @param  \DateTimeImmutable  $to  The later.
     */
    private static function secondsBetween(\DateTimeImmutable $from, \DateTimeImmutable $to): float
    {
        return (float) $to->format('U.u') - (float) $from->format('U.u');
    }

    /**
     * The source's ids for the people whose membership records a refresh of one person reads (MIG-29,
     * R87): every record of the source linked to that person, so a person merged from two records keeps
     * both, and every record linked to the person who pays for the household they are in here, whose
     * records its membership's dates come from.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<string>  $personReferences  The source's ids for the records of the person refreshed.
     * @return list<string>
     */
    private function refreshedReferences(int $pluginId, array $personReferences): array
    {
        $link = $this->links->find($pluginId, ImportLinkType::Person, $personReferences[0]);
        $person = $link === null ? null : Person::query()->whereKey($link->localId())->first();
        if ($person === null) {
            return $personReferences;
        }
        $household = $this->households->findForPerson($person);
        $people = $household === null ? [$person->id] : array_values(array_unique([$person->id, $household->payer_person_id]));

        return array_values(array_unique([...$personReferences, ...$this->links->personReferences($pluginId, $people)]));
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
     * @param  InstalledPlugin  $plugin  Its source, as installed.
     * @param  int  $pluginId  Its source's plugin record.
     * @param  ?list<string>  $only  The source's ids of the records of the one person of a refresh; null for a whole run.
     * @param  list<ImportedRecord>  $people  The people read.
     * @param  list<ImportedRecord>  $memberships  The memberships read.
     * @param  ?list<ImportedRecord>  $invoices  The invoices read; null where the source reads none.
     * @param  ?list<ImportedRecord>  $payments  The payments read; null where the source reads none.
     * @param  bool  $paymentsWhole  Whether every payment was read, not only those changed since a moment.
     * @param  ?ImportOutlines  $outlines  The outlines of a whole run of a source that gives them; null otherwise.
     * @param  list<ImportedRecord>  $groups  The source's groups, for a whole run of a source that reads them; empty otherwise.
     * @param  ?ImportSessionsRead  $sessions  What was read of the source's events, for a whole run of a source that reads them; null otherwise.
     * @param  ?array<int, array<string, array<string, string>>|string>  $providerPayments  The payment company's record of the legacy subscriptions' payments, for a whole run; null otherwise.
     * @param  ?ImportOutlines  $termsOutlines  The outlines that say whose past terms wait; null where every invoice of the payers read was.
     * @param  list<ImportedRecord>  $plans  The source's plans, where it reads them and the run is not a refresh; empty otherwise.
     * @param  ImportTally  $tally  What the run does.
     * @return list<array{measure: string, source: int, here: int}> The comparison; none for an incremental run.
     */
    private function place(ImportRunRecord $run, InstalledPlugin $plugin, int $pluginId, ?array $only, array $people, array $memberships, ?array $invoices, ?array $payments, bool $paymentsWhole, ?ImportOutlines $outlines, array $groups, ?ImportSessionsRead $sessions, ?array $providerPayments, ?ImportOutlines $termsOutlines, array $plans, ImportTally $tally): array
    {
        // What needs the whole source read: an incremental run, like a refresh, reads only part of it (MIG-6).
        $wholeSource = $only === null && ! $run->incremental();
        if ($plugin->can(ImportType::People->ability())) {
            [$chatTransport, $unnamed] = $this->chatAccounts->transportFor($plugin->name());
            if ($unnamed !== null) {
                $tally->chatTransportsUnnamed($unnamed);
            }
            foreach ($people as $record) {
                $this->people->place($pluginId, $record, $tally, $chatTransport, $run->dryRun);
            }
            $this->people->placeHouseholds($pluginId, $tally, $wholeSource, $run->unattended(), self::firstDays($memberships));
        }
        // The plans before the memberships, so a membership on a plan the run made is placed in the same run.
        [$planMap, $noPlan] = $this->plans->placeAll($pluginId, $plugin->name(), $plans, $tally, $wholeSource);
        if ($plugin->can(ImportType::Memberships->ability())) {
            $this->memberships->placeAll($pluginId, $memberships, $planMap, $tally, $noPlan);
        }
        if ($plugin->can(ImportType::People->ability())) {
            // After the memberships, since a subscription pays for the membership in force that covers its person.
            $this->legacySubscriptions->placeAll($pluginId, $people, $tally);
            $this->certifications->placeAll($pluginId, $plugin->name(), $people, $groups, $tally, $wholeSource);
            $this->signatures->placeAll($pluginId, $people, $memberships, $tally);
            $this->orientation->placeAll($pluginId, $people, $tally);
            $unread = $tally->whyGroupsUnread();
            if ($unread !== null) {
                $tally->difference(ImportTally::GROUP_TYPE, '', $unread);
            }
        }
        if ($sessions !== null) {
            $this->sessionImport->placeAll($pluginId, $plugin->name(), $sessions, $tally);
        }

        $money = $this->money->placeAll($pluginId, $invoices, $payments, $tally, $wholeSource, $paymentsWhole, $run->dryRun, $outlines);
        $terms = $plugin->can(ImportType::Memberships->ability()) ? $this->terms->placeAll($pluginId, $memberships, $money, $termsOutlines, $providerPayments, $wholeSource, $tally) : [];
        if ($run->incremental()) {
            return [];
        }

        return [...$this->comparison->rows($pluginId, $tally, $only === null), ...$this->money->comparisonRows($money, $only === null), ...$terms];
    }

    /**
     * Read every record of a type, a page at a time, to the end however many pages there are, keeping the
     * first record of each source id, since a source paged by position can give one record twice when its
     * records change during the read. A cursor the source gave before in the same read goes nowhere new,
     * so the read is endless and fails. A page refused as unavailable is asked for again, after a wait that
     * grows with each try, up to {@see UNAVAILABLE_TRIES} times; any other refusal fails the read at once.
     * Before each page and each wait, the run's time limit is checked.
     *
     * @param  ImportTimeLimit  $time  The run's time limit, which counts what is read.
     * @param  ImportSourceInterface  $source  The source, guarded.
     * @param  ImportType  $type  The type.
     * @param  ?list<string>  $onlyPeople  The source's ids of the only people wanted; null for every record.
     * @param  ?\DateTimeImmutable  $changedSince  Only the records changed since then; null for every record.
     * @param  bool  $outline  Whether each record is read as an outline.
     * @param  ?list<string>  $onlyRecords  The source's ids of the only records wanted; null for every record.
     * @param  ?string  $unread  Set to why the source gave none of the type though it reads it, where a page says its own settings leave it unread; left as it is otherwise.
     * @return list<ImportedRecord>
     *
     * @throws SourceRefused When the source refuses a read, or gives a cursor it gave before.
     * @throws RunOutOfTime When the run comes near its time limit.
     */
    private function every(ImportTimeLimit $time, ImportSourceInterface $source, ImportType $type, ?array $onlyPeople = null, ?\DateTimeImmutable $changedSince = null, bool $outline = false, ?array $onlyRecords = null, ?string &$unread = null): array
    {
        $records = [];
        $cursor = null;
        $given = [];
        do {
            $request = new ImportRequest($type, $cursor, $changedSince, self::PAGE, $onlyPeople, $outline, $onlyRecords);
            $time->stopIfNearlyUp($type);
            $page = $source->fetch($request);
            for ($try = 1; $page instanceof Refusal && $page->code === RefusalCode::Unavailable && $try <= self::UNAVAILABLE_TRIES; $try++) {
                $time->stopIfNearlyUp($type, self::UNAVAILABLE_WAIT_SECONDS * $try);
                $this->log->warning('An import source could not answer a read; it is asked again', ['type' => $type->value, 'try' => $try]);
                $this->pause->wait(self::UNAVAILABLE_WAIT_SECONDS * $try);
                $page = $source->fetch($request);
            }
            if ($page instanceof Refusal) {
                throw new SourceRefused($page);
            }
            $unread = $page->skippedReason ?? $unread;
            $ids = [];
            foreach ($page->records as $record) {
                if ($record->type === $type) {
                    $records[$record->externalId] ??= $record;
                    $ids[] = $record->externalId;
                }
            }
            $time->counted($type, $ids);
            $cursor = $page->nextCursor;
            if ($cursor !== null) {
                $print = hash('sha256', $cursor);
                if (isset($given[$print])) {
                    throw new SourceRefused(new Refusal(RefusalCode::Unavailable, "The source gave the same page of {$type->value} twice, so its pages would not come to an end.", 'The source\'s pages did not come to an end.'));
                }
                $given[$print] = true;
            }
        } while ($cursor !== null);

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
            type: ActorType::System,
            credentialType: CredentialType::None,
            requestId: is_string($requestId) ? $requestId : null,
            forPersonId: $run->startedByPerson ?? $this->actors->current()?->forPersonId,
            cause: 'importRun:'.$run->publicId->value,
        );
    }
}
