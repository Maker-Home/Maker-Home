<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\Sessions\ProgramInstructorList;
use App\Contracts\Sessions\ProgramRepository;
use App\Contracts\SettingsReader;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\HookName;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CredentialType;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PluginReferenceType;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionPlaceType;
use App\Http\Requests\Programs\ProgramFields;
use App\Http\Requests\Sessions\PricingLevelFields;
use App\Http\Requests\Sessions\SessionFields;
use App\Jobs\Hooks\RunHookListener;
use App\Listeners\Registrations\CancelRegistrationsOfCanceledSession;
use App\Listeners\Registrations\TellRegistrationsOfMovedSession;
use App\Models\Areas\Area;
use App\Models\Categories\Category;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionInstructor;
use App\Services\Programs\ProgramInstructors;
use App\Services\SessionRequests\SessionRequests;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use App\Services\Sessions\SessionRules;
use App\Support\Audit\Actor;
use App\Support\Documents\DocumentText;
use App\Support\Hooks\HookAnnouncement;
use App\Support\Hooks\HookQueue;
use App\Support\Imports\EventProgramMarks;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportSessionsRead;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\ImportTally;
use App\Support\Imports\LineDetails;
use App\Support\Imports\ProgramNameMatch;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\Sessions\BookedAreaInput;
use App\Support\Sessions\PricingLevelDetails;
use App\Support\Sessions\ProgramDetails;
use App\Support\Sessions\SessionInput;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionSchedule;
use App\Support\Sessions\SessionTimesInput;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;
use Psr\Clock\ClockInterface;

/**
 * Brings a source's events as live sessions here, made or changed through the events part's writer and nowhere else (MIG-2, MIG-6, MIG-22, MIG-23, MIG-25, EVT-1, EVT-11, EVT-18, CERT-11).
 *
 * An event whose title or tag the source's settings mark, or that carries no tag, is a session of an Event
 * program; every other is a session of the class its whole title names, made first where none is in use,
 * and a session keeps the type and the program it was first brought as, since its registrations were taken
 * at its own prices and seats. A class takes from the source its start, end, place and whether it is
 * published, and everything else from its program, which the import never writes once made: a price or
 * seat limit that differs is listed with both values. An Event program the import made follows the source
 * until one of its facts is changed here, which the digest kept on its link tells. A session the source
 * holds a registration for is published where the source publishes it, taught or not; one with none is
 * published only once a host of it can teach it, and is a draft until then. A host who is a person here is
 * added to a class's list of instructors as the import adds one, by the import's grant of its certification,
 * under the session's lock, one taken off the list here included, so a host is taken off at the source.
 * Hosts become instructors, never seats, and their registration codes are never read. Each session is placed in a
 * transaction of its own under the session's lock, where a digest of what the import last wrote, taken
 * from the session's rows so that a merge of an instructor is no change, tells whether it was changed
 * here, and one changed here that differs from the source is left and listed ({@see change()}); a refusal of any step writes nothing of the session, while its
 * registrations are still brought as records of their own. A move gives the reason that it moved in the
 * old member system. A session the source gives no place is held in the root area, the first area at the top
 * not retired, for its whole span, and is satisfied by being in any area here, so the import never moves it
 * from one area to another; a place the source later gives moves it elsewhere at those words. A session with
 * no start, end or category, one with no place where no area is at the top, or a value past the operation's
 * own limits, is listed not placed. Nothing is announced or charged; a run tells anybody three things only:
 * a session it publishes ends the open requests for its program, as the system; a move of a session that
 * had not ended tells the people who registered here, never those whose registrations an import brought;
 * and a whole read of the events cancels a session the source deleted that is not over and was not changed
 * here, with every registration the import brought silently, the registrations made here canceled, refunded
 * and told as after an admin's cancel, by the system (MIG-3, EVT-8). From a source that gives outlines, an
 * ended session is read in full once after it ends, and a session not placed on every run, after the others.
 *
 * @phpstan-type Wanted array{title: ?string, description: string, place: string|Area, audience: ProgramAudience, published: bool, memberPrice: ?Money, nonmemberPrice: ?Money, seats: ?int, startsAt: \DateTimeImmutable, endsAt: \DateTimeImmutable, tags: list<string>, hosts: list<string>}
 */
final readonly class SessionImport
{
    /** The type a run's lines name a session by. */
    private const string LINE_TYPE = 'events';

    /** Why a published session moved, as people read it. */
    public const string MOVE_REASON = 'Moved in the old member system.';

    /** Why a session the source deleted was canceled, as people read it. */
    public const string CANCEL_REASON = 'Canceled in the old member system.';

    /** What the run lists of a session the source deleted, which it canceled. */
    public const string GONE = 'The source no longer gives this event, so it was canceled here with its registrations.';

    /** What the run lists of a session the source deleted that was changed here, which it leaves. */
    public const string GONE_CHANGED_HERE = 'The source no longer gives this event, but it was changed here, so the import leaves it.';

    /** What the run lists of a linked session changed here, which it leaves. */
    public const string CHANGED_HERE = 'This event was changed here, so the import leaves it as it is.';

    /** What the run lists of a session whose program of type event, made by the import, was changed here, which it leaves. */
    public const string PROGRAM_CHANGED_HERE = 'This event\'s program was changed here, so the import leaves the program as it is.';

    /** What the run lists of a class brought as a draft because none of its hosts can teach it here. */
    public const string BROUGHT_AS_DRAFT = 'This event was brought as a draft: none of its hosts is a person here yet, so it has no instructor.';

    /** What the run lists of such a draft while none of its hosts can teach it yet, beside the notes its hosts give. */
    public const string STILL_A_DRAFT = 'This event is still a draft: it needs an instructor.';

    /** What the run lists of a class it publishes with no instructor, because people registered for it at the source. */
    public const string PUBLISHED_UNTAUGHT = 'This event was published with no instructor: people registered for it at the source, and none of its hosts can teach it here.';

    /** Why a session the source gives no place is not placed where no area is at the top to hold it. */
    private const string NO_PLACE = 'This event gives no place.';

    /** Why a published session the source now shows to its admins alone is not changed. */
    private const string NEVER_A_DRAFT = 'This event is shown at the source to its admins alone, and a published event is never taken back.';

    /** The step of a line that is information alone. */
    public const string NOTHING_TO_DO = 'Nothing to do';

    /** The step of a line that waits for the server's upgrade. */
    public const string UNTIL_UPGRADED = 'Nothing until the server\'s upgrade finishes';

    /** The step of a class with no instructor. */
    public const string NAME_AN_INSTRUCTOR = 'Name an instructor';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each session is placed in. Its default connection is asked at each call.
     * @param  ImportLinks  $links  The link of each session brought.
     * @param  ImportLinkColumns  $columns  Whether a link can name a session.
     * @param  ImportedDocuments  $documents  What is kept of each session read in full.
     * @param  SessionRepository  $repository  The events part's writer.
     * @param  SettingsReader  $settings  The organization's currency, the titles and tags that mark an event of type Event and the category of a session with no tag.
     * @param  ValidationFactory  $validation  Holds what is read to the operation's own limits.
     * @param  TellRegistrationsOfMovedSession  $moves  Tells the people who registered here for a session a run moves.
     * @param  PublicIdGenerator  $ids  Tells one move from another, so each person is told of it once.
     * @param  ProgramNameMatch  $match  The program a session's title names.
     * @param  ProgramRepository  $programs  That program's facts.
     * @param  ProgramInstructorList  $programInstructors  Which hosts are on that program's list of instructors.
     * @param  SessionInstructors  $instructors  Who teaches each session.
     * @param  ImportedRegistrations  $registrations  Brings the registrations of each session.
     * @param  SessionRequests  $requests  Tells the people who asked for a program of a session of it the run publishes.
     * @param  ActorContext  $actors  The run's actor, under which the requests are ended as the system.
     * @param  ProgramImport  $programImport  The program an event that is a class is of, made where none exists.
     * @param  Dispatcher  $jobs  Pushes the cancel of the registrations made here of a session the source deleted.
     * @param  HookQueue  $queue  The queue that job goes on.
     * @param  ClockInterface  $clock  When that cancel happened.
     * @param  SessionRules  $rules  The title of a session gone from the source.
     * @param  ProgramInstructors  $classLists  Adds a host to a class's list of instructors.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ImportLinks $links,
        private ImportLinkColumns $columns,
        private ImportedDocuments $documents,
        private SessionRepository $repository,
        private SettingsReader $settings,
        private ValidationFactory $validation,
        private TellRegistrationsOfMovedSession $moves,
        private PublicIdGenerator $ids,
        private ProgramNameMatch $match,
        private ProgramRepository $programs,
        private ProgramInstructorList $programInstructors,
        private SessionInstructors $instructors,
        private ImportedRegistrations $registrations,
        private SessionRequests $requests,
        private ActorContext $actors,
        private ProgramImport $programImport,
        private Dispatcher $jobs,
        private HookQueue $queue,
        private ClockInterface $clock,
        private SessionRules $rules,
        private ProgramInstructors $classLists,
    ) {}

    /**
     * Whether a link can name a session, and so whether a run reads sessions.
     */
    public function ready(): bool
    {
        return $this->columns->linksSessions();
    }

    /**
     * Of the sessions a source's list gives as outlines, the source's ids of those to read in full, in the
     * order they are read: first those not linked here that no run has read in full and failed to place,
     * so each run that reads one group brings sessions it has not brought before until none is left; then the
     * linked ones, which a session still to come is on every run; last those not linked here that an earlier
     * run read in full and did not place, so sessions the source keeps giving that cannot be placed never hold
     * the others back. In each, those not ended when the run began to read come first, by their start, then
     * the ended ones, newest first. A session is read in full where it gives an end and has nothing kept, or
     * its kept moment differs from the end it gives now, or it was not brought, or it had not ended when the
     * run began to read. One that gives no end is never read in full.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<ImportedRecord>  $listed  Every session as the source's list shows it.
     * @param  \DateTimeImmutable  $began  When the run began to read.
     * @return list<string>
     */
    public function toReadInFull(int $pluginId, array $listed, \DateTimeImmutable $began): array
    {
        $kept = $this->documents->keptRowsOf($pluginId, ImportType::Events);
        $linked = $this->links->linkedAmong($pluginId, ImportLinkType::Event, array_map(static fn (ImportedRecord $record): string => $record->externalId, $listed));
        $order = [];
        foreach ($listed as $record) {
            $end = ImportFields::moment($record->fields, ImportFields::ENDS_AT);
            if (! $end instanceof \DateTimeImmutable) {
                continue;
            }
            $start = ImportFields::moment($record->fields, ImportFields::STARTS_AT);
            $start = $start instanceof \DateTimeImmutable ? $start : $end;
            $row = $kept[$record->externalId] ?? null;
            $over = $end <= $began;
            if ($row !== null && $row['moment'] === ImportedDocuments::momentOf($end) && $row['brought'] && $over) {
                continue;
            }
            $tier = match (true) {
                isset($linked[$record->externalId]) => 1,
                $row !== null && ! $row['brought'] => 2,
                default => 0,
            };
            $order[] = [$record->externalId, $tier, $over, $start];
        }
        usort($order, static fn (array $a, array $b): int => [$a[1], $a[2]] <=> [$b[1], $b[2]] ?: ($a[2] ? $b[3] <=> $a[3] : $a[3] <=> $b[3]));

        return array_map(static fn (array $one): string => $one[0], $order);
    }

    /**
     * Place every session a whole run read: each read in full is made or changed, each that waits for a read
     * in full is counted, and one whose list gives no end is listed not placed. Each session is placed in a
     * transaction of its own. From a source that gives outlines, each read in full is kept as read: one
     * ended when the run began, with whether it was brought; one still to come and not placed, as not
     * brought, which puts it after the others the next time; and one still to come that is placed keeps
     * nothing, so it is read in full once more after it ends.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name, which its settings are kept under.
     * @param  ImportSessionsRead  $read  What was read of the source's events.
     * @param  ImportTally  $tally  What the run has done.
     * @param  bool  $wholeSource  Whether the list of events read is whole, so a session it did not give is ended.
     */
    public function placeAll(int $pluginId, string $sourceName, ImportSessionsRead $read, ImportTally $tally, bool $wholeSource = false): void
    {
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $general = $this->generalMarks($sourceName);
        $untagged = $this->untaggedCategory($sourceName);
        $root = self::rootArea();
        $toBring = 0;
        $kept = $read->fromOutlines ? $this->documents->keptRowsOf($pluginId, ImportType::Events) : [];
        foreach ($read->listed as $record) {
            $tally->read(ImportType::Events, $record->externalId);
            self::countAtSource($record, $tally);
            $end = ImportFields::moment($record->fields, ImportFields::ENDS_AT);
            if (! $end instanceof \DateTimeImmutable) {
                $tally->unplaced(self::LINE_TYPE, $record->externalId, $end === false ? 'This event\'s end is not a moment with an offset.' : 'This event gives no end.', details: self::line($record, null, "Give it an end at {$sourceName}", ImportStepPlace::Source));

                continue;
            }
            $full = $read->full[$record->externalId] ?? null;
            if ($full === null) {
                $toBring += isset($read->waiting[$record->externalId]) ? 1 : 0;

                continue;
            }
            $brought = $this->place($pluginId, $sourceName, $full, $currency, $general, $untagged, $root, $tally);
            if (! $read->fromOutlines) {
                continue;
            }
            if ($end < $read->began || ! $brought) {
                $this->connections->connection()->transaction(function () use ($pluginId, $record, $end, $brought): void {
                    $this->documents->keep($pluginId, ImportType::Events, $record->externalId, $end, $brought);
                });
            } elseif (isset($kept[$record->externalId])) {
                $this->connections->connection()->transaction(function () use ($pluginId, $record): void {
                    $this->documents->forget($pluginId, ImportType::Events, $record->externalId);
                });
            }
        }
        $tally->sessionsRead($read->fromOutlines, $toBring);
        if ($wholeSource) {
            $this->endGone($pluginId, $tally);
        }
        $this->listUnmatched($pluginId, $read, $general, $tally);
        if ($this->registrations->ready()) {
            $this->registrations->passOverEveryEndedBefore($pluginId);
        }
    }

    /**
     * End each linked session a whole read of the source's events did not give, each in a transaction of
     * its own under the session's lock (MIG-3, MIG-6, EVT-8): one not over and not changed here is canceled
     * with {@see CANCEL_REASON}, each registration the import brought canceled with it as one the source
     * canceled, silently; its hook goes nowhere under the import's actor, so the run pushes in the same
     * transaction the registrations part's listener of a canceled session, as the system, which cancels each
     * registration made here, refunds it in full and tells its person, as after an admin's cancel. Its link
     * and its registrations' links end as gone, counted changed and listed. One changed here is listed and
     * left: the source gives nothing to compare it with, so the digest kept on its link alone decides. One over, or canceled already, has its link ended and nothing more. A read that gave no event
     * ends none. While the migration that lets a link end so is pending, each is listed and left.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function endGone(int $pluginId, ImportTally $tally): void
    {
        $read = $tally->readOf(ImportType::Events);
        if ($read === []) {
            // A source that gives no event at all ends none, as one that gives no plan ends no plan.
            return;
        }
        foreach ($this->links->notAmong($pluginId, ImportLinkType::Event, $read) as $link) {
            $externalId = $link->source_reference;
            $named = $this->goneLine($link->localId());
            if (! $this->links->canEndGone()) {
                $tally->difference(self::LINE_TYPE, $externalId, sprintf(PeopleImport::UPGRADE_PENDING, 'this event'), details: $named(self::UNTIL_UPGRADED, null));

                continue;
            }
            $outcome = $this->connections->connection()->transaction(function () use ($pluginId, $link): ImportOutcome|string {
                $session = Session::query()->whereKey($link->localId())->lockForUpdate()->first();
                if ($session !== null && $session->canceled_at === null && ! $this->repository->isOver($session)) {
                    if ($this->changedHere($link->refresh(), $session)) {
                        return self::GONE_CHANGED_HERE;
                    }
                    $canceled = $this->repository->cancel($session, self::CANCEL_REASON);
                    if ($canceled instanceof Refusal) {
                        return self::wordsOf($canceled);
                    }
                    $this->registrations->endAllOf($pluginId, $session);
                    $this->jobs->dispatch((new RunHookListener(CancelRegistrationsOfCanceledSession::class, new HookAnnouncement(
                        $this->ids->next(),
                        HookName::SessionCanceled,
                        HookAnnouncement::VERSION,
                        \DateTimeImmutable::createFromInterface($this->clock->now()),
                        ['sessionId' => $session->public_id],
                        [],
                        [],
                        null,
                        null,
                        null,
                    )))->onQueue($this->queue->name));
                    $this->links->end($link, ImportLinkEnd::Gone);

                    return ImportOutcome::Changed;
                }
                $this->links->end($link, ImportLinkEnd::Gone);

                return ImportOutcome::Unchanged;
            });
            if ($outcome === self::GONE_CHANGED_HERE) {
                $tally->count(ImportOutcome::Unchanged);
                $tally->difference(self::LINE_TYPE, $externalId, self::GONE_CHANGED_HERE, details: $named(self::NOTHING_TO_DO, null));

                continue;
            }
            if (is_string($outcome)) {
                $tally->refused(self::LINE_TYPE, $externalId, $outcome, details: $named('Correct it here', ImportStepPlace::Here));

                continue;
            }
            $tally->count($outcome);
            if ($outcome === ImportOutcome::Changed) {
                $tally->difference(self::LINE_TYPE, $externalId, self::GONE, details: $named(self::NOTHING_TO_DO, null));
            }
        }
    }

    /**
     * Add to the run's comparison what the source says of one session as its list shows it: how many are
     * registered for it, its count where it gives one and otherwise its registrations not canceled, and how
     * many were checked in at it, none where it gives no count.
     *
     * @param  ImportedRecord  $record  The session, as an outline or in full.
     * @param  ImportTally  $tally  What the run has done.
     */
    private static function countAtSource(ImportedRecord $record, ImportTally $tally): void
    {
        $registered = ImportFields::amount($record->fields, ImportFields::REGISTRATION_COUNT);
        if (! is_int($registered)) {
            $registered = 0;
            for ($index = 0; array_key_exists(ImportFields::registrationField($index, ImportFields::REGISTRATION_ID), $record->fields); $index++) {
                $registered += ($record->fields[ImportFields::registrationField($index, ImportFields::REGISTRATION_CANCELED)] ?? false) === true ? 0 : 1;
            }
        }
        $checkedIn = ImportFields::amount($record->fields, ImportFields::CHECKED_IN_COUNT);
        $tally->sessionCounts($registered, is_int($checkedIn) ? $checkedIn : 0);
    }

    /**
     * List and count, on every whole run, each linked event of type Event of the source whose title, as the run
     * read it, matches more than one program the import did not make, or no program whole but holds a
     * program's name, and list one that now matches exactly one, so an admin sees what did not match on
     * every run and not only on the run that brought it; and count them by the tags they carry that mark an
     * event of type Event, and those with no tag. It is worked out from what the run read, with one read of the
     * linked sessions and the same few statements for their digests however many there are. An event of type Event
     * an admin has since made a class of, or changed here, is neither listed nor counted, since this system
     * is in charge of it.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportSessionsRead  $read  What was read of the source's events.
     * @param  EventProgramMarks  $general  What marks the source's events as of type Event.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function listUnmatched(int $pluginId, ImportSessionsRead $read, EventProgramMarks $general, ImportTally $tally): void
    {
        $titles = [];
        $tags = [];
        foreach ($read->listed as $record) {
            $fields = ($read->full[$record->externalId] ?? $record)->fields;
            $titles[$record->externalId] = ImportFields::text($fields, ImportFields::TITLE);
            $tags[$record->externalId] = [];
            for ($index = 0; array_key_exists(ImportFields::tagField($index), $fields); $index++) {
                $tag = ImportFields::text($fields, ImportFields::tagField($index));
                if ($tag !== null) {
                    $tags[$record->externalId][] = $tag;
                }
            }
        }
        $links = $this->links->linksAmong($pluginId, ImportLinkType::Event, array_map(strval(...), array_keys($titles)));
        $sessionKeys = array_values(array_filter(array_map(static fn (ImportLink $link): ?int => $link->session_id, $links), static fn (?int $key): bool => $key !== null));
        if ($sessionKeys === []) {
            return;
        }
        $sessions = Session::query()->whereKey($sessionKeys)->whereIn('program_id', Program::query()->select('id')->where('type', ProgramType::EventProgram->value))->get()->keyBy('id')->all();
        $kept = $this->columns->keepsDigest();
        $digests = $kept ? $this->digestsOf(array_values($sessions)) : [];
        // A session's own program is named by its title, and is no match of it.
        $programIds = Program::query()->whereKey(array_values(array_unique(array_map(static fn (Session $session): int => $session->program_id, $sessions))))->pluck('public_id', 'id')->all();
        $leftOut = [];
        foreach ($links as $externalId => $link) {
            $session = $link->session_id === null ? null : ($sessions[$link->session_id] ?? null);
            if ($session !== null && isset($programIds[$session->program_id])) {
                $leftOut[$externalId] = (string) $programIds[$session->program_id];
            }
        }
        $matches = $this->match->ofEach(array_intersect_key($titles, $links), $leftOut);
        foreach ($matches as $externalId => $match) {
            $link = $links[$externalId];
            $session = $link->session_id === null ? null : ($sessions[$link->session_id] ?? null);
            if ($session === null || ($kept && self::differs($link, $digests[$session->id]))) {
                continue;
            }
            $reference = (string) $externalId;
            $fields = $read->full[$reference]->fields ?? [];
            $line = static fn (string $step, ?ImportStepPlace $stepAt): LineDetails => new LineDetails($titles[$externalId] ?? null, self::momentOf($fields), PluginReferenceType::Session, $session->id, $step, $stepAt);
            $carried = $general->tagsOf($tags[$externalId] ?? []);
            if ($general->byTitle($titles[$externalId] ?? null)) {
                $tally->typeEventByTitle();
            } elseif ($carried !== [] || ($tags[$externalId] ?? []) === []) {
                $tally->typeEvent($carried);
            }
            $whole = $match['whole'];
            if (count($whole) > 1) {
                $own = $this->programImport->personMade($pluginId, array_map(strval(...), array_keys($whole)));
                $whole = count($own) === 1 ? [$own[0] => $whole[$own[0]]] : array_intersect_key($whole, array_flip($own === [] ? array_keys($whole) : $own));
            }
            if (count($whole) === 1) {
                $tally->difference(self::LINE_TYPE, $reference, 'This event now matches the program '.reset($whole).'. An event brought as an event of type Event stays one.', details: $line(self::NOTHING_TO_DO, null));
            } elseif ($whole !== []) {
                $tally->programMatch(false);
                $tally->difference(self::LINE_TYPE, $reference, 'This event matches more than one program: '.implode(', ', $whole).'.', details: $line('Rename all but one of the programs here', ImportStepPlace::Here));
            } elseif ($match['inParts'] !== []) {
                $tally->programMatch(true);
                $names = $match['inParts'];
                $tally->difference(self::LINE_TYPE, $reference, (count($names) === 1 ? 'This event\'s title holds the name of the program ' : 'This event\'s title holds the names of the programs ').implode(', ', $names).'. It was left an event of type Event.', details: $line(self::NOTHING_TO_DO, null));
            }
        }
    }

    /**
     * Place one session read in full: make it where it is not linked, change it where it is, and leave it
     * that was changed here. One not linked whose title or a tag marks it an event of type Event, or that has no
     * tag, is made an event of type Event; any other is made a session of the program {@see ProgramImport::programFor()} finds
     * or makes first, in a transaction of its own, or an event of type Event where that says it is one after all.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name.
     * @param  ImportedRecord  $record  The session in full.
     * @param  string  $currency  The organization's currency.
     * @param  EventProgramMarks  $general  What marks the source's events as of type Event.
     * @param  ?Category  $untagged  The category a session with no tag is given; null for none.
     * @param  ?Area  $root  The root area, which holds a session the source gives no place; null where no area is at the top.
     * @param  ImportTally  $tally  What the run has done.
     * @return bool Whether the session is linked here once it is placed.
     */
    private function place(int $pluginId, string $sourceName, ImportedRecord $record, string $currency, EventProgramMarks $general, ?Category $untagged, ?Area $root, ImportTally $tally): bool
    {
        $wanted = $this->wanted($record, $currency, $root);
        $link = $this->links->find($pluginId, ImportLinkType::Event, $record->externalId);
        if (is_string($wanted)) {
            $step = $wanted === self::NO_PLACE ? "Give it a place at {$sourceName}" : "Correct it at {$sourceName}";
            if ($link === null) {
                $tally->unplaced(self::LINE_TYPE, $record->externalId, $wanted, details: self::line($record, null, $step, ImportStepPlace::Source));
            } else {
                $tally->count(ImportOutcome::Unchanged);
                $tally->difference(self::LINE_TYPE, $record->externalId, $wanted, details: self::line($record, $link->localId(), $step, ImportStepPlace::Source));
                $this->placeRegistrationsAlone($pluginId, $sourceName, $link, $record, $tally);
            }

            return $link !== null;
        }
        $session = $link === null ? null : Session::query()->whereKey($link->localId())->first();
        if ($session === null) {
            $type = $general->isGeneral($wanted['title'], $wanted['tags']) ? ProgramType::EventProgram : ProgramType::ClassProgram;
            [$hosts, $hostNotes] = $this->hostsOf($pluginId, $wanted['hosts'], null, []);
            $hosts = self::mostOf($hosts, $hostNotes);
            $program = $this->programImport->programFor($pluginId, $sourceName, $record->externalId, $wanted, $hosts, $tally, $type, $untagged);
            if (is_string($program)) {
                [$step, $stepAt] = match ($program) {
                    ProgramImport::SEVERAL => ['Rename all but one of the programs here', null],
                    ProgramImport::NO_CATEGORY => ["Name a category for untagged events in the import's settings, or tag it at {$sourceName}", null],
                    default => ["Correct it at {$sourceName}", ImportStepPlace::Source],
                };
                $tally->unplaced(self::LINE_TYPE, $record->externalId, $program, details: self::line($record, null, $step, $stepAt));

                return false;
            }

            return $this->bringSession($pluginId, $sourceName, $record, $wanted, $program, $tally);
        }
        $this->change($pluginId, $sourceName, $link, $session, $record, $wanted, $untagged, $tally);

        return true;
    }

    /**
     * Make a session of its program, not linked yet, with its hosts named its instructors, from the program's
     * list for a class and from the roll for an event, and published where the source publishes it, over or
     * not, in one call of the sessions part and one transaction, so a refusal of any step writes nothing. A
     * class's host who is not on its list is added to it first, in the same transaction ({@see addHosts()}).
     * A class none of whose hosts can teach it is published with no instructor where the source holds a
     * registration for it, and otherwise brought as a draft with no instructor, which a later run publishes
     * once one of its hosts can teach it ({@see change()}); either is listed so. Its registrations are brought
     * in the same transaction ({@see ImportedRegistrations}).
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name.
     * @param  ImportedRecord  $record  The session in full.
     * @param  Wanted  $wanted  What was read.
     * @param  ProgramDetails  $program  Its program.
     * @param  ImportTally  $tally  What the run has done.
     * @return bool Whether it was made.
     */
    private function bringSession(int $pluginId, string $sourceName, ImportedRecord $record, array $wanted, ProgramDetails $program, ImportTally $tally): bool
    {
        $externalId = $record->externalId;
        [$hosts, $notes, $toAdd] = $this->hostsOf($pluginId, $wanted['hosts'], $program, []);
        $registered = $program->isClass() && $this->registrations->holdsAny($record);
        $connection = $this->connections->connection();
        $connection->beginTransaction();
        try {
            $people = self::mostOf($this->addHosts($program, $hosts, $toAdd, $notes), $notes);
            $published = $wanted['published'] && ($people !== [] || ! $program->isClass() || $registered);
            if ($people === [] && $program->isClass()) {
                $notes[] = $published ? self::PUBLISHED_UNTAUGHT : self::BROUGHT_AS_DRAFT;
            }
            $inArea = $wanted['place'] instanceof Area;
            $made = $this->repository->bring(
                new SessionInput(['programId'], programId: $program->id),
                self::placeInputOf($wanted['place']),
                new SessionTimesInput($wanted['startsAt'], $wanted['endsAt'], $inArea ? [new BookedAreaInput($wanted['place']->public_id)] : []),
                $published,
                $people,
                $registered,
            );
            if ($made instanceof Refusal) {
                $connection->rollBack();
                $tally->unplaced(self::LINE_TYPE, $externalId, self::wordsOf($made), details: self::line($record, null, "Correct it at {$sourceName}", ImportStepPlace::Source));

                return false;
            }
            $sessionLink = $this->links->link($pluginId, ImportLinkType::Event, $externalId, $made->id);
            $this->keepDigest($sessionLink, $made);
            $this->registrations->place($pluginId, $sourceName, $made, $sessionLink, $record, $tally, $this->repository->isOver($made));
            $connection->commit();
        } catch (\Throwable $thrown) {
            $connection->rollBack();

            throw $thrown;
        }
        $tally->count(ImportOutcome::Made);
        foreach ([...self::differencesFromProgram($wanted, $program), ...$notes] as $note) {
            $tally->difference(self::LINE_TYPE, $externalId, $note, details: $this->noteLine($note, $wanted, $made->id, $program));
        }
        // Told as a class published here tells them, once it is on record; a draft, or a class over, tells nobody.
        if ($published) {
            $this->tellRequests($made);
        }

        return true;
    }

    /**
     * The people a session's hosts are linked to here, each once, in the source's order, with a note for each
     * host not linked to a person here; and of a class's, those to add to its list of instructors: neither on
     * the list nor named on the session already. Nothing is written.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<string>  $hosts  The source's ids for its hosts, in order.
     * @param  ?ProgramDetails  $program  The session's program, whose list a class's host is added to; null for none yet.
     * @param  list<int>  $named  The row keys of the people named on the session already, who stay without being asked again.
     * @return array{0: list<Person>, 1: list<string>, 2: array<int, string>} The people; the notes; the source's id of each host to add, by the person's row key.
     */
    private function hostsOf(int $pluginId, array $hosts, ?ProgramDetails $program, array $named): array
    {
        $people = [];
        $references = [];
        $notes = [];
        foreach ($hosts as $host) {
            $link = $this->links->find($pluginId, ImportLinkType::Person, $host);
            $person = $link === null ? null : Person::query()->whereKey($link->localId())->first();
            if ($person === null) {
                $notes[] = "This event's host {$host} is not a person here yet, so they are not named an instructor.";

                continue;
            }
            $people[$person->id] ??= $person;
            $references[$person->id] ??= $host;
        }
        $toAdd = [];
        if ($program !== null && $program->isClass()) {
            $listed = $this->programInstructors->listInstructors($program->key, array_keys($people));
            foreach ($references as $key => $reference) {
                if (! in_array($key, $listed, true) && ! in_array($key, $named, true)) {
                    $toAdd[$key] = $reference;
                }
            }
        }

        return [array_values($people), $notes, $toAdd];
    }

    /**
     * Add each of a class's hosts to add to its list of instructors, in the open transaction, as the import
     * adds one ({@see ProgramInstructors::addFromImport()}), so they hold its certification for its teachers
     * (CERT-11), whatever it carries, one taken off the list here included. One added, or on the list
     * already, teaches it; one the addition refuses is left out, with a note for an admin.
     *
     * @param  ProgramDetails  $program  The session's program.
     * @param  list<Person>  $people  The people its hosts are here, as {@see hostsOf()} found them.
     * @param  array<int, string>  $toAdd  The source's id of each host to add, by the person's row key.
     * @param  list<string>  $notes  The notes listed for the session, to which one is added for each left out.
     * @return list<Person> Of the people, those who may teach it, in the source's order.
     */
    private function addHosts(ProgramDetails $program, array $people, array $toAdd, array &$notes): array
    {
        if ($toAdd === []) {
            return $people;
        }
        $class = Program::query()->whereKey($program->key)->firstOrFail();
        $teachers = [];
        foreach ($people as $person) {
            $reference = $toAdd[$person->id] ?? null;
            if ($reference === null) {
                $teachers[] = $person;

                continue;
            }
            $added = $this->classLists->addFromImport($class, $person);
            if ($added instanceof Refusal) {
                $notes[] = "This event's host {$reference} could not be added to the list of instructors of the program {$program->name} here, so they are not named an instructor: {$added->message}";
            } else {
                $teachers[] = $person;
            }
        }

        return $teachers;
    }

    /**
     * Of the people to teach a session, the first {@see SessionInstructors::MOST}, with a note where more are given.
     *
     * @param  list<Person>  $people  The people, in the source's order.
     * @param  list<string>  $notes  The notes listed for the session, to which that one is added.
     * @return list<Person>
     */
    private static function mostOf(array $people, array &$notes): array
    {
        if (count($people) <= SessionInstructors::MOST) {
            return $people;
        }
        $notes[] = 'This event has more than '.SessionInstructors::MOST.' hosts here, so only the first '.SessionInstructors::MOST.' are its instructors.';

        return array_slice($people, 0, SessionInstructors::MOST);
    }

    /**
     * Hold what was read of a linked session to who may teach it (EVT-18). A class not published that nobody
     * teaches is published where the source publishes it and holds a registration for it, taught or not, with
     * a note where nobody teaches it; and otherwise where the source publishes it once one of its hosts can
     * teach it. While none can, it stays a draft, whether the source publishes it or not, and
     * {@see STILL_A_DRAFT} is listed after the notes its hosts give, each a line of its own; and one that is over stays a draft, since a session over
     * is never published.
     *
     * @param  Session  $session  The linked session.
     * @param  bool  $untaught  Whether it is a class not published that nobody teaches.
     * @param  bool  $registered  Whether the source holds a registration for it.
     * @param  Wanted  $wanted  What was read.
     * @param  list<Person>  $people  Who of its hosts may teach it.
     * @param  list<string>  $notes  The notes listed for it.
     * @return array{0: Wanted, 1: list<string>} What was read, held so; the notes.
     */
    private function heldToTeachers(Session $session, bool $untaught, bool $registered, array $wanted, array $people, array $notes): array
    {
        if ($untaught && $registered && $wanted['published']) {
            if ($people === []) {
                $notes[] = self::PUBLISHED_UNTAUGHT;
            }
        } elseif ($untaught && $people === []) {
            $wanted['published'] = false;
            $notes[] = self::STILL_A_DRAFT;
        } elseif ($untaught && $wanted['published'] && $this->repository->isOver($session)) {
            $wanted['published'] = false;
        }

        return [$wanted, $notes];
    }

    /**
     * What the run lists of a class whose source differs from its program in a member's price, a
     * nonmember's price or a seat limit, each with both values: the program is this system's record, and the
     * import never writes it.
     *
     * @param  Wanted  $wanted  What was read.
     * @param  ProgramDetails  $program  The class's program.
     * @return list<string>
     */
    private static function differencesFromProgram(array $wanted, ProgramDetails $program): array
    {
        $notes = [];
        // The source has one price of each, which is held to the program's first level offered (EVT-43).
        $first = array_values(array_filter($program->pricingLevels, static fn (PricingLevelDetails $level): bool => ! $level->retired))[0] ?? null;
        foreach ([['member price', $wanted['memberPrice'], $first?->memberPrice], ['nonmember price', $wanted['nonmemberPrice'], $first?->nonmemberPrice]] as [$what, $source, $here]) {
            if ($source?->amount !== $here?->amount || $source?->currency !== $here?->currency) {
                $notes[] = ($source === null ? "This event has no {$what} at the source" : "This event's {$what} at the source is ".LedgerAmounts::words($source))
                    .($here === null ? ", and its program here has no {$what}." : ", and its program's is ".LedgerAmounts::words($here).'.')." A session's prices are its program's.";
            }
        }
        if ($wanted['seats'] !== $program->seats) {
            $notes[] = ($wanted['seats'] === null ? 'This event has no seat limit at the source' : "This event's seat limit at the source is {$wanted['seats']}")
                .($program->seats === null ? ', and its program here has none.' : ", and its program's is {$program->seats}.")." A session's seats are its program's.";
        }

        return $notes;
    }

    /**
     * Change a linked session to what was read, only where it differs, in one transaction: a refusal of any
     * step undoes every step of the session's and is listed as a difference. Whether it was changed here is
     * decided under the session's lock, taken first as the events part's writers take it, before anything is
     * written, so a change an admin saves while the run reads is never written over. A session is left as
     * changed here only where the digest kept on its link differs from the session as it stands and the
     * session differs from what the source gives now in at least one field ({@see differencesHere()}): it has
     * nothing written, and is counted refused and listed. Where the digest differs and nothing differs from the
     * source, it is placed as one not changed here, which writes nothing and keeps its digest afresh, so the
     * next run reads it as unchanged. What was read before the lock (its
     * program, who teaches it, its hosts) is safe to act on, since a change of who teaches it meanwhile is a
     * change here. A class's host who is not on its list is added to it under the lock, with the session's own
     * changes, so a refusal of those undoes the addition too ({@see addHosts()}). Its registrations are brought in the same transaction, under the same lock, whether the
     * session was changed, left as changed here, or refused a change ({@see ImportedRegistrations}), since each
     * is a record of its own.
     *
     * A draft session with no instructor, as one brought with no host who can teach it is, has its hosts named
     * before it is published, and is published as {@see heldToTeachers()} decides from who may teach it once
     * its hosts are added, which tells the people waiting on its program.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name.
     * @param  ImportLink  $link  The session's link.
     * @param  Session  $session  The linked session.
     * @param  ImportedRecord  $record  The session in full.
     * @param  Wanted  $wanted  What was read.
     * @param  ?Category  $untagged  The category a session with no tag brings to its program of type event; null for none.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function change(int $pluginId, string $sourceName, ImportLink $link, Session $session, ImportedRecord $record, array $wanted, ?Category $untagged, ImportTally $tally): void
    {
        $externalId = $record->externalId;
        $program = $this->programs->getByKeys([$session->program_id])[$session->program_id] ?? throw new \LogicException('A session names a program that is on record.');
        $named = array_map(static fn (Person $person): int => $person->id, $this->instructors->of([$session])[$session->id] ?? []);
        [$hosts, $notes, $toAdd] = $this->hostsOf($pluginId, $wanted['hosts'], $program, $named);
        $wasPublished = $session->published_at !== null;
        $untaught = $program->isClass() && ! $wasPublished && $named === [];
        $registered = $program->isClass() && $this->registrations->holdsAny($record);
        $connection = $this->connections->connection();
        $level = $connection->transactionLevel();
        $connection->beginTransaction();
        try {
            $session = Session::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            [$asRead, $differences] = $this->changedHere($link->refresh(), $session) ? $this->differencesNow($session, $hosts, $toAdd, $notes, $untaught, $registered, $wanted) : [$wanted, []];
            if ($differences !== []) {
                $tally->refused(self::LINE_TYPE, $externalId, self::CHANGED_HERE, details: self::wantedLine($asRead, $session->id, self::NOTHING_TO_DO, null, $differences));
                $this->registrations->place($pluginId, $sourceName, $session, $link, $record, $tally, $this->repository->isOver($session));
                $connection->commit();

                return;
            }
            // The session's own changes are undone alone where one is refused, so its registrations are still brought.
            $connection->beginTransaction();
            $people = self::mostOf($this->addHosts($program, $hosts, $toAdd, $notes), $notes);
            [$wanted, $notes] = $this->heldToTeachers($session, $untaught, $registered, $wanted, $people, $notes);
            // A program of type event the import made follows the source from a session still to come, until it is changed here.
            $followed = $this->repository->isOver($session) ? false : $this->programImport->follow($pluginId, $program, $wanted, $untagged);
            if ($followed === null) {
                $notes[] = self::PROGRAM_CHANGED_HERE;
            }
            if ($followed instanceof Refusal) {
                $outcome = $followed;
            } elseif ($untaught) {
                // Its hosts are named first, since a session is published only with someone named to teach it (EVT-18).
                $taught = $this->taught($session, $people, $named, $program, $notes);
                $outcome = $taught instanceof Refusal ? $taught : $this->changed($session, $wanted, $registered);
                $outcome = $outcome instanceof Refusal ? $outcome : ($outcome || $taught);
            } else {
                $outcome = $this->changed($session, $wanted, $registered);
            }
            if (! $outcome instanceof Refusal && $followed === true) {
                $outcome = true;
            }
            if (! $outcome instanceof Refusal && ! $untaught) {
                $taught = $this->taught($session, $people, $named, $program, $notes);
                $outcome = $taught instanceof Refusal ? $taught : ($outcome || $taught);
            }
            if ($outcome instanceof Refusal) {
                $connection->rollBack();
            } else {
                $this->keepDigest($link, $session);
                $connection->commit();
            }
            $this->registrations->place($pluginId, $sourceName, $session, $link, $record, $tally, $this->repository->isOver($session));
            $connection->commit();
        } catch (\Throwable $thrown) {
            while ($connection->transactionLevel() > $level) {
                $connection->rollBack();
            }

            throw $thrown;
        }
        if ($outcome instanceof Refusal) {
            $tally->count(ImportOutcome::Unchanged);
            $tally->difference(self::LINE_TYPE, $externalId, 'This event differs here, and is not changed: '.self::wordsOf($outcome), details: self::wantedLine($wanted, $session->id, $outcome->message === self::NEVER_A_DRAFT ? 'Cancel it here if it should not be shown' : 'Correct it here', ImportStepPlace::Here));

            return;
        }
        $tally->count($outcome ? ImportOutcome::Changed : ImportOutcome::Unchanged);
        $notes = [...($followed === true ? [] : self::differencesFromProgram($wanted, $program)), ...$notes];
        // A session this run published tells the people who asked for its program, as one published here does.
        if (! $wasPublished && $wanted['published']) {
            $this->tellRequests($session);
        }
        foreach ($notes as $note) {
            $tally->difference(self::LINE_TYPE, $externalId, $note, details: $this->noteLine($note, $wanted, $session->id, $program));
        }
    }

    /**
     * Bring the registrations of a linked session whose own record cannot be read as a session, in a
     * transaction of their own under the session's lock: the session is left as it is, and each registration is
     * a record of its own.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name.
     * @param  ImportLink  $link  The session's link.
     * @param  ImportedRecord  $record  The session in full.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function placeRegistrationsAlone(int $pluginId, string $sourceName, ImportLink $link, ImportedRecord $record, ImportTally $tally): void
    {
        if (! $this->registrations->ready()) {
            return;
        }
        $this->connections->connection()->transaction(function () use ($pluginId, $sourceName, $link, $record, $tally): void {
            $session = Session::query()->whereKey($link->localId())->lockForUpdate()->first();
            if ($session !== null) {
                $this->registrations->place($pluginId, $sourceName, $session, $link, $record, $tally, $this->repository->isOver($session));
            }
        });
    }

    /**
     * Set a linked session's instructors whole to its hosts, in the open transaction, where they differ. A
     * class whose hosts name nobody to teach it keeps those it has, with a note, since a session is taught.
     *
     * @param  Session  $session  The session.
     * @param  list<Person>  $people  Who its hosts are here, as {@see hostsOf()} found them.
     * @param  list<int>  $named  The row keys of those named on it now.
     * @param  ProgramDetails  $program  Its program.
     * @param  list<string>  $notes  The notes listed for it, to which one is added for a class left as it is.
     * @return bool|Refusal Whether they changed; the refusal of setting them.
     */
    private function taught(Session $session, array $people, array $named, ProgramDetails $program, array &$notes): bool|Refusal
    {
        $wanted = array_map(static fn (Person $person): int => $person->id, $people);
        $sorted = $wanted;
        $had = $named;
        sort($sorted);
        sort($had);
        if ($sorted === $had) {
            return false;
        }
        if ($program->isClass() && $people === []) {
            $notes[] = 'None of this event\'s hosts can teach it here, so its instructors are left as they are.';

            return false;
        }
        $set = $this->instructors->set($session, $people);

        return $set instanceof Refusal ? $set : true;
    }

    /**
     * Make each change a linked session needs, in the open transaction: its times and place, and its
     * publishing, each only where it differs. A session is sent none of its program's facts.
     *
     * @param  Session  $session  The linked session.
     * @param  Wanted  $wanted  What was read.
     * @param  bool  $registered  Whether the source holds a registration for it, so it is published as an import brings one ({@see SessionRepository::publishBrought()}).
     * @return bool|Refusal Whether anything changed; the first refusal met.
     */
    private function changed(Session $session, array $wanted, bool $registered): bool|Refusal
    {
        $published = $session->published_at !== null;
        if ($published && ! $wanted['published']) {
            return new Refusal(RefusalCode::InvalidArgument, self::NEVER_A_DRAFT, 'A published session is never made a draft.');
        }
        $over = $this->repository->isOver($session);
        $any = false;
        if ($published && ! $over) {
            // Its prices are its program's and the import changes none, so it is held to the same check as it stands.
            $rules = $this->repository->rulesOf($session);
            $lacks = SessionRepository::lacksToPublish(true, true, $rules->program->registration, $rules->whoCanCome->audience, $rules->offered());
            if ($lacks !== []) {
                return SessionRepository::incomplete($lacks);
            }
        }
        if (! self::sameSchedule($session, $wanted)) {
            $moved = $this->repository->schedule($session, self::scheduleOf($session, $wanted), true);
            if ($moved instanceof Refusal) {
                return $moved;
            }
            // The source tells its own registrants of a move, and nobody is told of a move of a session that had ended.
            if (! $over) {
                $this->moves->tell($moved, $this->ids->next()->value, $this->registrations->broughtOf($moved));
            }
            $any = true;
        }
        if (! $published && $wanted['published']) {
            $done = $registered ? $this->repository->publishBrought($session) : $this->repository->publish($session);
            if ($done instanceof Refusal) {
                return $done;
            }
            $any = true;
        }

        return $any;
    }

    /**
     * Whether the digest kept on a linked session's link says it was changed here since the import last wrote
     * on it: it differs from the session's as it stands ({@see change()} says what more leaves it so). A link with no digest, or while none can be kept, is read as
     * not changed.
     *
     * @param  ImportLink  $link  The session's link.
     * @param  Session  $session  The session.
     */
    private function changedHere(ImportLink $link, Session $session): bool
    {
        if (! $this->columns->keepsDigest()) {
            return false;
        }

        return $link->written_digest !== null && self::differs($link, $this->digestOf($session));
    }

    /**
     * Whether the digest kept on a link differs from a session's as it stands; a link with none does not.
     *
     * @param  ImportLink  $link  The session's link.
     * @param  string  $digest  The session's digest as it stands.
     */
    private static function differs(ImportLink $link, string $digest): bool
    {
        return $link->written_digest !== null && ! hash_equals($link->written_digest, $digest);
    }

    /**
     * Keep on a session's link the digest of the session as the import has just written it, in the open
     * transaction, where it differs from the one kept; nothing while none can be kept.
     *
     * @param  ImportLink  $link  The session's link.
     * @param  Session  $session  The session.
     */
    private function keepDigest(ImportLink $link, Session $session): void
    {
        if (! $this->columns->keepsDigest()) {
            return;
        }
        $digest = $this->digestOf($session->refresh());
        if ($link->written_digest !== $digest) {
            $link->written_digest = $digest;
            $link->save();
        }
    }

    /**
     * The digest of what the import writes on a session, as it stands here ({@see digestsOf()}).
     *
     * @param  Session  $session  The session.
     */
    private function digestOf(Session $session): string
    {
        return $this->digestsOf([$session])[$session->id];
    }

    /**
     * The digest of what the import writes on each of some events, as each stands here, with the same few
     * statements however many there are: a SHA-256 of a fixed, ordered encoding of, for an event of type Event
     * alone, its title, description, audience, how a person comes, its two prices, its seat limit and its
     * categories' public ids sorted, since a class holds none of them; and for every event whether it is
     * published, whether it is canceled, the words of its place, its start and end, and the row
     * keys of who teaches it sorted ({@see SessionInstructor}), never the people's ids: a merge moves those rows
     * to the person kept in place, so a merge alone changes nothing, while an instructor removed or added
     * here still does. The import's own naming keeps the rows of those it names again
     * ({@see SessionInstructors::set()}), and the digest is taken after its write, from the rows as they stand.
     * The one case a merge is read as a change here is where both people merged taught the same session, so
     * one row goes: the session is then left as changed here, the safe side.
     *
     * @param  list<Session>  $sessions  The sessions.
     * @return array<int, string> By the sessions' row keys.
     */
    private function digestsOf(array $sessions): array
    {
        if ($sessions === []) {
            return [];
        }
        $moment = static fn (\DateTimeInterface $at): string => \DateTimeImmutable::createFromInterface($at)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u');
        $instructors = [];
        foreach (SessionInstructor::query()->whereIn('session_id', array_map(static fn (Session $session): int => $session->id, $sessions))->get(['id', 'session_id']) as $row) {
            $instructors[$row->session_id][] = $row->id;
        }
        $digests = [];
        foreach ($sessions as $session) {
            $spans = [[$moment($session->starts_at), $moment($session->ends_at)]];
            $taught = $instructors[$session->id] ?? [];
            sort($taught);
            $parts = [$session->published_at !== null, $session->canceled_at !== null, $session->place_words, $spans, $taught];
            $digests[$session->id] = hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        return $digests;
    }

    /**
     * Whether a linked session's place, start and end are what was read.
     *
     * @param  Session  $session  The session.
     * @param  array{place: string|Area, startsAt: \DateTimeImmutable, endsAt: \DateTimeImmutable}  $wanted  What was read.
     */
    private static function sameSchedule(Session $session, array $wanted): bool
    {
        return self::samePlace($session, $wanted['place'])
            && $session->starts_at->getTimestamp() === $wanted['startsAt']->getTimestamp() && $session->ends_at->getTimestamp() === $wanted['endsAt']->getTimestamp();
    }

    /**
     * Whether a linked session is where what was read puts it: elsewhere at the same words, or, for a session
     * the source gives no place, in any area here, so an admin's choice of area stands.
     *
     * @param  Session  $session  The session.
     * @param  string|Area  $place  The words of a place elsewhere, or the root area.
     */
    private static function samePlace(Session $session, string|Area $place): bool
    {
        return $place instanceof Area
            ? $session->place_type === SessionPlaceType::Area
            : $session->place_type === SessionPlaceType::Elsewhere && $session->place_words === $place;
    }

    /**
     * The move that gives a linked session what was read: its start and end, and its place where it is not
     * there already ({@see samePlace()}); a session moved into the root area books it for its whole span, and
     * one in an area here keeps its areas, each part moved with its start.
     *
     * @param  Session  $session  The session.
     * @param  array{place: string|Area, startsAt: \DateTimeImmutable, endsAt: \DateTimeImmutable}  $wanted  What was read.
     */
    private static function scheduleOf(Session $session, array $wanted): SessionSchedule
    {
        $place = $wanted['place'];
        if (self::samePlace($session, $place)) {
            return new SessionSchedule($wanted['startsAt'], $wanted['endsAt'], null, null, self::MOVE_REASON, byMove: true);
        }

        return new SessionSchedule($wanted['startsAt'], $wanted['endsAt'], $place instanceof Area ? [new BookedAreaInput($place->public_id)] : [], self::placeInputOf($place), self::MOVE_REASON, byMove: true);
    }

    /**
     * The place a session is given from what was read: elsewhere at the words the source gives, or in the root area.
     *
     * @param  string|Area  $place  The words of a place elsewhere, or the root area.
     */
    private static function placeInputOf(string|Area $place): SessionPlaceInput
    {
        return $place instanceof Area ? new SessionPlaceInput(SessionPlaceType::Area) : new SessionPlaceInput(SessionPlaceType::Elsewhere, words: $place);
    }

    /**
     * The root area: the first area at the top, by when it was made, that is not retired; null where there is none.
     */
    private static function rootArea(): ?Area
    {
        return Area::query()->whereNull('parent_id')->whereNull('retired_at')->orderBy('id')->first();
    }

    /**
     * What marks a source's events as of type Event: the titles and the tags its settings list.
     *
     * @param  string  $sourceName  The source's name.
     */
    private function generalMarks(string $sourceName): EventProgramMarks
    {
        return EventProgramMarks::of($this->settings->structured(ImportSettings::EVENT_TAGS), $this->settings->structured(ImportSettings::EVENT_TITLES), $sourceName);
    }

    /**
     * The category in use the setting names for a source's events with no tag; null where it names none,
     * or one not in use any more.
     *
     * @param  string  $sourceName  The source's name.
     */
    private function untaggedCategory(string $sourceName): ?Category
    {
        $id = $this->settings->structured(ImportSettings::UNTAGGED_EVENT_CATEGORY)[$sourceName] ?? null;

        return is_string($id) ? Category::query()->where('public_id', $id)->whereNull('retired_at')->first() : null;
    }

    /**
     * What a record of a session in full says it is, held to the operation's own limits; the words of why it
     * cannot be placed otherwise.
     *
     * @param  ImportedRecord  $record  The session in full.
     * @param  string  $currency  The organization's currency.
     * @param  ?Area  $root  The root area, which holds a session the source gives no place; null where no area is at the top, when such a session is not placed.
     * @return Wanted|string
     */
    private function wanted(ImportedRecord $record, string $currency, ?Area $root): array|string
    {
        $fields = $record->fields;
        $start = ImportFields::moment($fields, ImportFields::STARTS_AT);
        if (! $start instanceof \DateTimeImmutable) {
            return $start === false ? 'This event\'s start is not a moment with an offset.' : 'This event gives no start.';
        }
        $end = ImportFields::moment($fields, ImportFields::ENDS_AT);
        if (! $end instanceof \DateTimeImmutable) {
            return $end === false ? 'This event\'s end is not a moment with an offset.' : 'This event gives no end.';
        }
        $place = ImportFields::text($fields, ImportFields::PLACE) ?? $root;
        if ($place === null) {
            return self::NO_PLACE;
        }
        $audience = match (ImportFields::text($fields, ImportFields::AUDIENCE) ?? ImportFields::AUDIENCE_EVERYONE) {
            ImportFields::AUDIENCE_EVERYONE => ProgramAudience::Everyone,
            ImportFields::AUDIENCE_MEMBERS, ImportFields::AUDIENCE_ADMINS => ProgramAudience::Members,
            default => null,
        };
        if ($audience === null) {
            return 'Who this event is for is not one of everyone, members and admins.';
        }
        $prices = [];
        foreach ([ImportFields::MEMBER_PRICE => 'member', ImportFields::NONMEMBER_PRICE => 'nonmember'] as $field => $who) {
            $amount = ImportFields::amount($fields, $field);
            if ($amount === false || ($amount !== null && $amount < 0)) {
                return "This event's {$who} price is not a whole number of minor units, 0 or more.";
            }
            $prices[$who] = $amount === null ? null : new Money($amount, $currency);
        }
        $seats = ImportFields::amount($fields, ImportFields::SEAT_LIMIT);
        if ($seats === false || ($seats !== null && $seats < 1)) {
            return 'This event\'s seat limit is not a whole number above zero.';
        }
        $tags = [];
        for ($index = 0; array_key_exists(ImportFields::tagField($index), $fields); $index++) {
            $tag = ImportFields::text($fields, ImportFields::tagField($index));
            if ($tag !== null) {
                $tags[] = $tag;
            }
        }
        $hosts = [];
        for ($index = 0; array_key_exists(ImportFields::instructorField($index), $fields); $index++) {
            $host = ImportFields::text($fields, ImportFields::instructorField($index));
            if ($host !== null) {
                $hosts[] = $host;
            }
        }
        $title = ImportFields::text($fields, ImportFields::TITLE);
        $description = DocumentText::body(is_string($fields[ImportFields::DESCRIPTION] ?? null) ? trim($fields[ImportFields::DESCRIPTION]) : '');
        $refused = $this->beyondLimits($title, $description, $place, $prices, $seats, $start, $end);
        if ($refused !== null) {
            return $refused;
        }

        return [
            'title' => $title,
            'description' => $description,
            'place' => $place,
            'audience' => $audience,
            'published' => ImportFields::text($fields, ImportFields::AUDIENCE) !== ImportFields::AUDIENCE_ADMINS,
            'memberPrice' => $prices['member'],
            'nonmemberPrice' => $prices['nonmember'],
            'seats' => $seats,
            'startsAt' => $start,
            'endsAt' => $end,
            'tags' => $tags,
            'hosts' => $hosts,
        ];
    }

    /**
     * The words of the first of the operation's own limits that what was read goes beyond; null where it
     * keeps to every one.
     *
     * @param  ?string  $title  The title.
     * @param  string  $description  The description.
     * @param  string|Area  $place  The words of a place elsewhere, or the root area.
     * @param  array<string, ?Money>  $prices  The prices given, by whose.
     * @param  ?int  $seats  The seat limit.
     * @param  \DateTimeImmutable  $start  Its start.
     * @param  \DateTimeImmutable  $end  Its end.
     */
    private function beyondLimits(?string $title, string $description, string|Area $place, array $prices, ?int $seats, \DateTimeImmutable $start, \DateTimeImmutable $end): ?string
    {
        $body = [
            'description' => $description,
            'place' => $place instanceof Area ? ['type' => SessionPlaceType::Area->value] : ['type' => SessionPlaceType::Elsewhere->value, 'words' => $place],
            'startsAt' => $start->format(\DateTimeInterface::ATOM),
            'endsAt' => $end->format(\DateTimeInterface::ATOM),
        ];
        if ($title !== null) {
            $body['name'] = $title;
        }
        if ($seats !== null) {
            $body['seats'] = $seats;
        }
        $level = [];
        foreach ($prices as $who => $price) {
            if ($price !== null) {
                $level[$who.'Price'] = ['amount' => $price->amount, 'currency' => $price->currency];
            }
        }
        $body['pricingLevels'] = [$level];
        $program = ProgramFields::rules(true);
        $validator = $this->validation->make($body, [
            'name' => ['sometimes', ...array_slice($program['name'], 1)],
            'description' => $program['description'],
            'seats' => $program['seats'],
            ...PricingLevelFields::rules(),
            ...SessionFields::placeRules(true),
            ...SessionFields::timesRules(true),
        ]);

        return $validator->fails() ? (string) $validator->errors()->first() : null;
    }

    /**
     * What a line about a session read says beside its reason: its title and start at the source, and the session
     * here where there is one.
     *
     * @param  ImportedRecord  $record  The session as read.
     * @param  ?int  $sessionId  The row key of the session here; null for none.
     * @param  string  $step  What settles it.
     * @param  ?ImportStepPlace  $stepAt  Where.
     */
    private static function line(ImportedRecord $record, ?int $sessionId, string $step, ?ImportStepPlace $stepAt): LineDetails
    {
        return new LineDetails(ImportFields::text($record->fields, ImportFields::TITLE), self::momentOf($record->fields), $sessionId === null ? null : PluginReferenceType::Session, $sessionId, $step, $stepAt);
    }

    /**
     * What a line about a session read and understood says beside its reason, as {@see line()} does.
     *
     * @param  Wanted  $wanted  What was read.
     * @param  int  $sessionId  The row key of the session here.
     * @param  string  $step  What settles it.
     * @param  ?ImportStepPlace  $stepAt  Where.
     * @param  list<array{field: string, source: ?string, here: ?string}>  $differences  The fields that differ.
     */
    private static function wantedLine(array $wanted, int $sessionId, string $step, ?ImportStepPlace $stepAt, array $differences = []): LineDetails
    {
        return new LineDetails($wanted['title'], $wanted['startsAt'], PluginReferenceType::Session, $sessionId, $step, $stepAt, $differences);
    }

    /**
     * What a line about a session gone from the source says beside its reason: its title and start here.
     *
     * @param  int  $sessionId  The session's row key.
     * @return \Closure(string, ?ImportStepPlace): LineDetails
     */
    private function goneLine(int $sessionId): \Closure
    {
        $session = Session::query()->whereKey($sessionId)->first();
        $title = $session === null ? null : ($this->rules->of([$session])[$session->id] ?? null)?->title;
        $at = $session?->starts_at === null ? null : \DateTimeImmutable::createFromInterface($session->starts_at);

        return static fn (string $step, ?ImportStepPlace $stepAt): LineDetails => new LineDetails($title, $at, $session === null ? null : PluginReferenceType::Session, $session?->id, $step, $stepAt);
    }

    /**
     * The start a record of a session gives; null where it gives none that can be read.
     *
     * @param  array<string, mixed>  $fields  The record's fields.
     */
    private static function momentOf(array $fields): ?\DateTimeImmutable
    {
        $at = ImportFields::moment($fields, ImportFields::STARTS_AT);

        return $at instanceof \DateTimeImmutable ? $at : null;
    }

    /**
     * What a note about a session says beside it: the step it asks, and for a program changed here, how the
     * program differs from what the source gives.
     *
     * @param  string  $note  The note.
     * @param  Wanted  $wanted  What was read.
     * @param  int  $sessionId  The session's row key.
     * @param  ProgramDetails  $program  Its program.
     */
    private function noteLine(string $note, array $wanted, int $sessionId, ProgramDetails $program): LineDetails
    {
        if (in_array($note, [self::BROUGHT_AS_DRAFT, self::STILL_A_DRAFT, self::PUBLISHED_UNTAUGHT], true)) {
            return self::wantedLine($wanted, $sessionId, self::NAME_AN_INSTRUCTOR, ImportStepPlace::Here);
        }
        if ($note === self::PROGRAM_CHANGED_HERE) {
            return self::wantedLine($wanted, $sessionId, self::NOTHING_TO_DO, null, $this->programDifferences($wanted, $program));
        }
        if (str_starts_with($note, "This event's host ") && str_contains($note, 'is not a person here yet')) {
            return self::wantedLine($wanted, $sessionId, "Link the host's record to a person here", null);
        }
        if (str_starts_with($note, "This event's host ")) {
            return self::wantedLine($wanted, $sessionId, "Add them to the program's instructors", ImportStepPlace::Here);
        }
        if (str_starts_with($note, 'This event has more than ')) {
            return self::wantedLine($wanted, $sessionId, self::NOTHING_TO_DO, null);
        }

        return self::wantedLine($wanted, $sessionId, 'Change the program here if it should follow', ImportStepPlace::Here);
    }

    /**
     * How a program of type Event changed here differs from what the source gives, each part only where it differs.
     *
     * @param  Wanted  $wanted  What was read.
     * @param  ProgramDetails  $program  The program.
     * @return list<array{field: string, source: ?string, here: ?string}>
     */
    private function programDifferences(array $wanted, ProgramDetails $program): array
    {
        $shown = static fn (?Money $price): string => $price === null ? 'no price' : LedgerAmounts::words($price);
        $seats = static fn (?int $limit): string => $limit === null ? 'no limit' : (string) $limit;
        $first = array_values(array_filter($program->pricingLevels, static fn (PricingLevelDetails $level): bool => ! $level->retired))[0] ?? null;
        $differences = [];
        if ($wanted['title'] !== null && $wanted['title'] !== $program->name) {
            $differences[] = ['field' => 'name', 'source' => $wanted['title'], 'here' => $program->name];
        }
        if ($wanted['description'] !== $program->description) {
            $differences[] = ['field' => 'description', 'source' => null, 'here' => null];
        }
        if ($wanted['audience'] !== $program->whoCanCome->audience) {
            $differences[] = ['field' => 'audience', 'source' => $wanted['audience']->value, 'here' => $program->whoCanCome->audience->value];
        }
        foreach ([['memberPrice', $wanted['memberPrice'], $first?->memberPrice], ['nonmemberPrice', $wanted['nonmemberPrice'], $first?->nonmemberPrice]] as [$field, $source, $here]) {
            if ($source?->amount !== $here?->amount || $source?->currency !== $here?->currency) {
                $differences[] = ['field' => $field, 'source' => $shown($source), 'here' => $shown($here)];
            }
        }
        if ($wanted['seats'] !== $program->seats) {
            $differences[] = ['field' => 'seats', 'source' => $seats($wanted['seats']), 'here' => $seats($program->seats)];
        }
        $tags = $wanted['tags'];
        $categories = array_map(strval(...), Category::query()->whereKey($program->categoryKeys)->pluck('name')->all());
        sort($tags);
        sort($categories);
        if ($tags !== [] && $tags !== $categories) {
            $differences[] = ['field' => 'categories', 'source' => implode(', ', $tags), 'here' => implode(', ', $categories)];
        }

        return $differences;
    }

    /**
     * How a linked session whose digest differs differs from what the source gives now, read under its lock,
     * where nothing is added to its program's list of instructors, so it is set against those of its hosts who
     * teach it without one, held to who may teach it as a session placed is ({@see heldToTeachers()}).
     *
     * @param  Session  $session  The session, locked.
     * @param  list<Person>  $hosts  The people its hosts are here, as {@see hostsOf()} found them.
     * @param  array<int, string>  $toAdd  The source's id of each host who would be added to its program's list, by the person's row key.
     * @param  list<string>  $notes  The notes listed for it.
     * @param  bool  $untaught  Whether it is a class not published that nobody teaches.
     * @param  bool  $registered  Whether the source holds a registration for it.
     * @param  Wanted  $wanted  What was read.
     * @return array{0: Wanted, 1: list<array{field: string, source: ?string, here: ?string}>} What was read, held so; the fields that differ.
     */
    private function differencesNow(Session $session, array $hosts, array $toAdd, array $notes, bool $untaught, bool $registered, array $wanted): array
    {
        $listed = self::mostOf(array_values(array_filter($hosts, static fn (Person $person): bool => ! isset($toAdd[$person->id]))), $notes);
        [$asRead] = $this->heldToTeachers($session, $untaught, $registered, $wanted, $listed, $notes);

        return [$asRead, $this->differencesHere($session, $asRead, $listed, $this->instructors->of([$session])[$session->id] ?? [])];
    }

    /**
     * How a session differs from what the source gives, in the parts its digest covers, each only where they
     * disagree; who teaches it by the people's names, as the system names a person, in order of name, joined by
     * commas, none where there are none.
     *
     * @param  Session  $session  The session.
     * @param  Wanted  $wanted  What was read.
     * @param  list<Person>  $people  The people the source's hosts would make its instructors.
     * @param  list<Person>  $teaching  The people who teach it here.
     * @return list<array{field: string, source: ?string, here: ?string}>
     */
    private function differencesHere(Session $session, array $wanted, array $people, array $teaching): array
    {
        $moment = static fn (\DateTimeInterface $at): string => \DateTimeImmutable::createFromInterface($at)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $differences = [];
        if ($session->starts_at->getTimestamp() !== $wanted['startsAt']->getTimestamp()) {
            $differences[] = ['field' => 'startsAt', 'source' => $moment($wanted['startsAt']), 'here' => $moment($session->starts_at)];
        }
        if ($session->ends_at->getTimestamp() !== $wanted['endsAt']->getTimestamp()) {
            $differences[] = ['field' => 'endsAt', 'source' => $moment($wanted['endsAt']), 'here' => $moment($session->ends_at)];
        }
        if (! self::samePlace($session, $wanted['place'])) {
            $differences[] = ['field' => 'place', 'source' => is_string($wanted['place']) ? $wanted['place'] : null, 'here' => $session->place_words ?? $session->place_type?->value];
        }
        $published = $session->published_at !== null;
        if ($published !== $wanted['published']) {
            $differences[] = ['field' => 'published', 'source' => $wanted['published'] ? 'published' : 'draft', 'here' => $published ? 'published' : 'draft'];
        }
        if ($session->canceled_at !== null) {
            $differences[] = ['field' => 'canceled', 'source' => 'live', 'here' => 'canceled'];
        }
        $keys = static function (array $of): array {
            $keys = array_map(static fn (Person $person): int => $person->id, $of);
            sort($keys);

            return $keys;
        };
        if ($keys($people) !== $keys($teaching)) {
            $differences[] = ['field' => 'instructors', 'source' => self::namesOf($people), 'here' => self::namesOf($teaching)];
        }

        return $differences;
    }

    /**
     * Some people's names, as the system names a person, in order of name and then of record, joined by
     * commas; null where there are none.
     *
     * @param  list<Person>  $people  The people.
     */
    private static function namesOf(array $people): ?string
    {
        usort($people, static fn (Person $a, Person $b): int => [$a->display_name, $a->id] <=> [$b->display_name, $b->id]);

        return $people === [] ? null : implode(', ', array_map(static fn (Person $person): string => $person->display_name, $people));
    }

    /**
     * The words of a refusal, as an admin reads them on the run's line: what it says, then what it says of
     * each field.
     *
     * @param  Refusal  $refusal  The refusal.
     */
    private static function wordsOf(Refusal $refusal): string
    {
        $words = [$refusal->message];
        foreach ($refusal->fields as $why) {
            if (! in_array($why, $words, true)) {
                $words[] = $why;
            }
        }

        return implode(' ', $words);
    }

    /**
     * The drafts an import brought that the rule of publishing publishes, for the one-off command that
     * publishes them once: each class linked to a source's event, not canceled, not private and not published, that nobody is
     * named to teach and that holds a registration not canceled, in the order they were made. One with someone
     * named to teach it is a draft for another reason, the source showing it to its admins alone, and is left.
     *
     * @return list<array{session: Session, program: string}> Each draft, with its program's name.
     */
    public function registeredDrafts(): array
    {
        $drafts = array_values(Session::query()
            ->whereNull('sessions.canceled_at')
            ->whereNull('sessions.published_at')
            ->where('sessions.private', false)
            ->whereIn('sessions.program_id', Program::query()->select('programs.id')->where('programs.type', ProgramType::ClassProgram->value))
            ->whereExists(static fn (Builder $links): Builder => $links->selectRaw('1')->from('import_links')->whereColumn('import_links.session_id', 'sessions.id')->where('import_links.type', ImportLinkType::Event->value)->whereNull('import_links.ended_at'))
            ->whereNotExists(static fn (Builder $taught): Builder => $taught->selectRaw('1')->from('session_instructors')->whereColumn('session_instructors.session_id', 'sessions.id'))
            ->whereExists(static fn (Builder $seats): Builder => $seats->selectRaw('1')->from('registrations')->whereColumn('registrations.session_id', 'sessions.id')->whereNull('registrations.canceled_at'))
            ->orderBy('sessions.id')
            ->get()
            ->all());
        /** @var array<int, string> $names */
        $names = Program::query()->whereKey(array_values(array_unique(array_map(static fn (Session $session): int => $session->program_id, $drafts))))->pluck('name', 'id')->all();

        return array_map(static fn (Session $session): array => ['session' => $session, 'program' => $names[$session->program_id] ?? ''], $drafts);
    }

    /**
     * Publish one of {@see registeredDrafts()} as a run publishes a class the source holds registrations for
     * ({@see SessionRepository::publishBrought()}), and tell the people with an open request for its program,
     * as a run that publishes a class does. It is called under an actor of the import.
     *
     * @param  Session  $session  The draft.
     * @return Session|Refusal The session published; the sessions part's refusal, which changes nothing.
     */
    public function publishRegistered(Session $session): Session|Refusal
    {
        $done = $this->repository->publishBrought($session);
        if (! $done instanceof Refusal) {
            $this->tellRequests($done);
        }

        return $done;
    }

    /**
     * End the open requests for a class's program and tell each person, as the listener on a class published
     * here does ({@see SessionRequests::scheduled()}). It runs as the system and not as the import, whose
     * writes announce nothing, since a request is made here and is no record the run brings: each request's
     * end announces its own hook (MIG-22). The audit trail still names the run as its cause.
     *
     * @param  Session  $session  The class the run published.
     */
    private function tellRequests(Session $session): void
    {
        $run = $this->actors->current();
        $this->actors->actingAs(new Actor(
            origin: ActorOrigin::Job,
            type: ActorType::System,
            credentialType: CredentialType::None,
            requestId: $run?->requestId,
            forPersonId: $run?->forPersonId,
            cause: $run->cause ?? 'importRun',
        ), fn (): int => $this->requests->scheduled($session));
    }
}
