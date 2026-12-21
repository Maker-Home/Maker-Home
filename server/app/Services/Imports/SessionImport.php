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
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CredentialType;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Integrations\ImportType;
use App\Enums\Sessions\ProgramAudience;
use App\Enums\Sessions\ProgramType;
use App\Enums\Sessions\SessionPlaceType;
use App\Http\Requests\Programs\ProgramFields;
use App\Http\Requests\Sessions\PricingLevelFields;
use App\Http\Requests\Sessions\SessionFields;
use App\Listeners\Registrations\TellRegistrationsOfMovedSession;
use App\Models\Categories\Category;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Models\Programs\Program;
use App\Models\Sessions\Session;
use App\Models\Sessions\SessionInstructor;
use App\Services\SessionRequests\SessionRequests;
use App\Services\Sessions\SessionInstructors;
use App\Services\Sessions\SessionRepository;
use App\Support\Audit\Actor;
use App\Support\Documents\DocumentText;
use App\Support\Imports\EventProgramMarks;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportSessionsRead;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\ImportTally;
use App\Support\Imports\ProgramNameMatch;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\Sessions\PricingLevelDetails;
use App\Support\Sessions\ProgramDetails;
use App\Support\Sessions\SessionInput;
use App\Support\Sessions\SessionPlaceInput;
use App\Support\Sessions\SessionSchedule;
use App\Support\Sessions\SessionTimesInput;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;

/**
 * Brings a source's events as live sessions here (docs/design.md MIG-6, MIG-22, MIG-23, MIG-25, EVT-1, EVT-6,
 * EVT-11, EVT-18, EVT-28, EVT-29, CERT-11): each session the source gives is made, or changed where it is
 * linked already, through the events part's writer, {@see SessionRepository}, and nowhere else. A person registers
 * and pays here, while the source may still take registrations for the same session.
 *
 * Which events are classes is the source's settings ({@see EventProgramMarks}, MIG-2): an event whose
 * title is listed as marking an event of type Event, one that carries a tag listed as marking one, or no tag at all, is an
 * event of type Event; every other is a session of the program {@see ProgramImport::programFor()} finds by its whole
 * title, or makes from the session first, in a transaction of its own, where no program in use has the title,
 * so the event is a class in the run that makes its program. Of the source's fields a class takes its start and end, its place and whether it
 * is published: its title, categories, who can come, whether agreements are asked, prices, materials fee and
 * seats are its program's, read from the program at each moment, and its tags bring no category of its own.
 * Where the source's member's price, nonmember's price or seat limit differs from the program's, each
 * difference is listed with both values, since the program is this system's record and the import changes a
 * class's program no more once it is made. A program of type event the import made follows the source: a
 * run that reads a linked session of it still to come brings the source's title, description, who it is for,
 * prices, seats and categories to the program, until one of them is changed here, which the digest kept on
 * the program's link tells ({@see ProgramImport::follow()}); from then the program is left and listed so. A class keeps nothing of the source's description: no description, no note and no
 * picture is written on it, and nothing is listed for it, since a class has no text of its own (EVT-1) and
 * its note is the events role's word for that one class, which a copy of the program's text would only
 * repeat. A class the source gives with one or more registrations not canceled is published where the source
 * shows it to everyone or to members, over or not, whether or not one of its hosts is on its program's list
 * of instructors, since people registered for it there and the source published it; one none of whose hosts
 * is on the list is published with no instructor and listed so. A class with no such registration needs an
 * instructor from its program's list to be published (EVT-18, CERT-11), so one none of whose hosts is on
 * that list is brought as a draft with no instructor and listed so; the run that first finds one of its hosts
 * on the list names them and publishes it where the source publishes it, and one over by then stays a draft,
 * unless the source by then holds a registration for it. A host not on the list is listed and not named. A
 * class is made with its hosts named and published where the source shows it to everyone or to members,
 * whether it is over or not, as an event of type Event is, in one call of the events part
 * ({@see SessionRepository::bring()}), so a refusal of any step writes nothing: a class of the past is the history
 * its registrations are brought to, and a draft is seen by nobody. Only a whole title names a program: a part
 * of one is not the name, and a class of the wrong program would sell at its price and grant its
 * certification. A session whose title only holds a program's name beside other words, or matches more than
 * one program the import did not make, is an event of type Event, and every whole run lists each such linked
 * event of type Event and counts it on the comparison, with the linked events of type Event by the tags that mark them
 * and those with no tag ({@see listUnmatched()}). A session keeps the type it was first brought as: a session
 * of type Event that a later run finds matching one program stays one and is listed on every whole run, since an
 * session's program is named when it is made and never changes once it is published, and its registrations,
 * here and brought, were taken at its own prices and seats, which a program would change under the people
 * who paid. A class whose program is later renamed or retired stays a session of it.
 *
 * Each host is the source's id for a person. The session's instructors are set whole to the people those
 * ids are linked to here ({@see SessionInstructors::set()}, which sends nothing); a host not linked to a
 * person here is listed, the first {@see SessionInstructors::MOST} are taken and one more is listed. A host is
 * an instructor of the session, never a seat, and their registration's code is never read (MIG-6). The
 * relationship `instructor` gives them what EVT-11 gives an instructor of a session registered for here,
 * the roster and the marks, for as long as EVT-11 says, and nothing more. A linked session's hosts are set
 * whole by each run that reads it in full, keeping one named already and naming a new one only from the
 * program's list; a refusal leaves them as they are and is listed with its words.
 *
 * A session changed here is left (MIG-25): each session's link keeps a digest of what the import last wrote
 * on it ({@see digestsOf()}), which holds who teaches it by their rows, so merging an instructor here is not
 * a change, but where both people merged taught the session it is read as one and the session is left, and a run that reads a linked session in full whose digest here differs, worked
 * out under the session's lock before anything is written, leaves it as it is, counts it refused and lists it, as the people import leaves a person who signs in here. An
 * session canceled here is changed here. A link with no digest yet is read as not changed, and the run
 * writes one. While the digest cannot be kept, none is, and every linked session is brought up to date.
 *
 * An event of type Event has the source's title, description, start and end. Its place is always a
 * place elsewhere, with the source's words: no area is named, held or opened, since the source's place is
 * free text. Who it is for is the source's: for everyone, or for members; one the source shows to its
 * admins alone is made a draft for members, never published. How a person comes is {@see registrationOf()}.
 * Its seat limit is the source's, and none given is no limit. Its categories are those its tags bring
 * ({@see ImportedCategories}), and one more than a session names is listed as a difference; a session
 * with no tag is in the category the source's setting names ({@see ImportSettings::UNTAGGED_EVENT_CATEGORY}),
 * and is not placed where it names none. A value the operation's own
 * limits would refuse ({@see SessionFields}), a session with no start, no end, no place or no category left,
 * and any refusal of the events part, list the session not placed, with the words of the limit or refusal.
 *
 * Taken where the design is silent: everything else a session has (whether agreements are asked, the guest limit, the refund
 * terms, the waiting list, what its registrations open) is what a new event of type Event takes when nothing is
 * sent, so a registration made here follows this system's terms; and an imported session that is published is
 * published at the moment of the run that makes it, as calendars do, since the source gives no moment of
 * publishing and the import claims nothing it did not see.
 *
 * A linked session read in full is compared with what was read, and only what differs is changed, with the
 * events part's change of facts, of times and place (a move gives the reason that it moved in the old
 * member system) and publishing. Nothing different is unchanged. A refusal of any of them changes nothing
 * of that session and is listed as a difference, as is a published session the source now shows to its admins
 * alone, since a published session is never taken back, and one still to come that would lose a price it
 * needs. A session made here, never linked, is never touched.
 *
 * Each registration the source holds for a session read in full is brought after the session, in the session's
 * transaction and under its lock, as a real registration here, paid or owed in the old member system and
 * charged nothing here ({@see ImportedRegistrations}).
 *
 * Everything is written as the import, so nothing is announced and nobody is posted to or charged (MIG-22,
 * MIG-23): no hook of the session's, no outside listing, no chat post and no webhook. A run tells anybody two
 * things. A class it publishes, by bringing it or by a later run that publishes it, tells the people with an
 * open request for its program as a class published here does ({@see SessionRequests::scheduled()}): each request
 * ends as scheduled with its own hook, as the system and not as the import, since a request is made here and
 * is no record the run brings, and its person is told once, so a later run of the same session tells nobody again, and a
 * class that is over or canceled when it arrives, a draft and a private one tell nobody. And a
 * move: where a run moves a linked session that had not ended, by its times before the move, the people who
 * registered for it here are sent the notice a move by an admin sends them
 * ({@see TellRegistrationsOfMovedSession::tell()}), in the move's own transaction, a session of a class's as a
 * session of an event's. Those whose registrations an import brought are told nothing by the run, since the source tells
 * its own registrants; a move made by an admin here tells them as it tells everyone. One a run brings is
 * brought after the move, at the times it now has. A move of a session that had ended tells nobody, a session
 * with no registration tells nobody, and naming a host
 * as an instructor tells nobody. From a source that gives outlines, what is kept of each session read in full is the last
 * moment its outline gives, with whether it was brought ({@see ImportedDocuments}). A brought session keeps it
 * only from a run that began to read after that moment, so an ended session that was brought is read in full
 * once after it ends, and again only when the source moves its end. A session not placed keeps it whether it
 * has ended or not: it is still read in full on every run, but after the others. While a link cannot name an
 * session, no session is read.
 *
 * @phpstan-type Wanted array{title: ?string, description: string, place: string, audience: ProgramAudience, published: bool, memberPrice: ?Money, nonmemberPrice: ?Money, seats: ?int, startsAt: \DateTimeImmutable, endsAt: \DateTimeImmutable, tags: list<string>, hosts: list<string>}
 */
final readonly class SessionImport
{
    /** The type a run's lines name a session by. */
    private const string LINE_TYPE = 'events';

    /** Why a published session moved, as people read it. */
    public const string MOVE_REASON = 'Moved in the old member system.';

    /** What the run lists of a linked session changed here, which it leaves. */
    public const string CHANGED_HERE = 'It was changed here, so the import leaves it as it is.';

    /** What the run lists of a session whose program of type event, made by the import, was changed here, which it leaves. */
    public const string PROGRAM_CHANGED_HERE = 'Its program was changed here, so the import leaves the program as it is.';

    /** What the run lists of a class brought as a draft because none of its hosts can teach it here. */
    public const string BROUGHT_AS_DRAFT = 'Brought as a draft: none of its hosts is a person here yet, so it has no instructor.';

    /** What the run lists of such a draft while none of its hosts can teach it yet, in place of any other line about its hosts. */
    public const string STILL_A_DRAFT = 'Still a draft: it needs an instructor.';

    /** What the run lists of a class it publishes with no instructor, because people registered for it at the source. */
    public const string PUBLISHED_UNTAUGHT = 'Published with no instructor: people registered for it at the source, and none of its hosts can teach it here.';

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
     */
    public function placeAll(int $pluginId, string $sourceName, ImportSessionsRead $read, ImportTally $tally): void
    {
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $general = $this->generalMarks($sourceName);
        $untagged = $this->untaggedCategory($sourceName);
        $toBring = 0;
        $kept = $read->fromOutlines ? $this->documents->keptRowsOf($pluginId, ImportType::Events) : [];
        foreach ($read->listed as $record) {
            $tally->read(ImportType::Events, $record->externalId);
            self::countAtSource($record, $tally);
            $end = ImportFields::moment($record->fields, ImportFields::ENDS_AT);
            if (! $end instanceof \DateTimeImmutable) {
                $tally->unplaced(self::LINE_TYPE, $record->externalId, $end === false ? 'Its end is not a moment with an offset.' : 'It gives no end.');

                continue;
            }
            $full = $read->full[$record->externalId] ?? null;
            if ($full === null) {
                $toBring += isset($read->waiting[$record->externalId]) ? 1 : 0;

                continue;
            }
            $brought = $this->place($pluginId, $sourceName, $full, $currency, $general, $untagged, $tally);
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
        $this->listUnmatched($pluginId, $read, $general, $tally);
        if ($this->registrations->ready()) {
            $this->registrations->passOverEveryEndedBefore($pluginId);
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
                $tally->difference(self::LINE_TYPE, $reference, 'It now matches the program '.reset($whole).'. An event brought as an event of type Event stays one.');
            } elseif ($whole !== []) {
                $tally->programMatch(false);
                $tally->difference(self::LINE_TYPE, $reference, 'It matches more than one program: '.implode(', ', $whole).'.');
            } elseif ($match['inParts'] !== []) {
                $tally->programMatch(true);
                $names = $match['inParts'];
                $tally->difference(self::LINE_TYPE, $reference, (count($names) === 1 ? 'Its title holds the name of ' : 'Its title holds the names of ').implode(', ', $names).'; it was left an event of type Event.');
            }
        }
    }

    /**
     * Place one session read in full: make it where it is not linked, change it where it is, and leave it
     * where it was changed here. One not linked whose title or a tag marks it an event of type Event, or that has no
     * tag, is made an event of type Event; any other is made a session of the program {@see ProgramImport::programFor()} finds
     * or makes first, in a transaction of its own, or an event of type Event where that says it is one after all.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name.
     * @param  ImportedRecord  $record  The session in full.
     * @param  string  $currency  The organization's currency.
     * @param  EventProgramMarks  $general  What marks the source's events as of type Event.
     * @param  ?Category  $untagged  The category a session with no tag is given; null for none.
     * @param  ImportTally  $tally  What the run has done.
     * @return bool Whether the session is linked here once it is placed.
     */
    private function place(int $pluginId, string $sourceName, ImportedRecord $record, string $currency, EventProgramMarks $general, ?Category $untagged, ImportTally $tally): bool
    {
        $wanted = $this->wanted($record, $currency);
        $link = $this->links->find($pluginId, ImportLinkType::Event, $record->externalId);
        if (is_string($wanted)) {
            if ($link === null) {
                $tally->unplaced(self::LINE_TYPE, $record->externalId, $wanted);
            } else {
                $tally->count(ImportOutcome::Unchanged);
                $tally->difference(self::LINE_TYPE, $record->externalId, $wanted);
                $this->placeRegistrationsAlone($pluginId, $link, $record, $tally);
            }

            return $link !== null;
        }
        $session = $link === null ? null : Session::query()->whereKey($link->localId())->first();
        if ($session === null) {
            $type = $general->isGeneral($wanted['title'], $wanted['tags']) ? ProgramType::EventProgram : ProgramType::ClassProgram;
            [$hosts] = $this->hostsOf($pluginId, $wanted['hosts'], null, []);
            $program = $this->programImport->programFor($pluginId, $sourceName, $record->externalId, $wanted, $hosts, $tally, $type, $untagged);
            if (is_string($program)) {
                $tally->unplaced(self::LINE_TYPE, $record->externalId, $program);

                return false;
            }

            return $this->bringSession($pluginId, $record, $wanted, $program, $tally);
        }
        $this->change($pluginId, $link, $session, $record, $wanted, $untagged, $tally);

        return true;
    }

    /**
     * Make a session of its program, not linked yet, with its hosts named its instructors, from the program's
     * list for a class and from the roll for an event, and published where the source publishes it, over or
     * not, in one call of the sessions part and one transaction, so a refusal of any step writes nothing. A
     * class none of whose hosts is on that list is published with no instructor where the source holds a
     * registration for it, and otherwise brought as a draft with no instructor, which a later run publishes
     * once one of its hosts can teach it ({@see change()}); either is listed so. Its registrations are brought
     * in the same transaction ({@see ImportedRegistrations}).
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportedRecord  $record  The session in full.
     * @param  Wanted  $wanted  What was read.
     * @param  ProgramDetails  $program  Its program.
     * @param  ImportTally  $tally  What the run has done.
     * @return bool Whether it was made.
     */
    private function bringSession(int $pluginId, ImportedRecord $record, array $wanted, ProgramDetails $program, ImportTally $tally): bool
    {
        $externalId = $record->externalId;
        [$people, $notes] = $this->hostsOf($pluginId, $wanted['hosts'], $program, []);
        $registered = $program->isClass() && $this->registrations->holdsAny($record);
        $published = $wanted['published'] && ($people !== [] || ! $program->isClass() || $registered);
        if ($people === [] && $program->isClass()) {
            $notes[] = $published ? self::PUBLISHED_UNTAUGHT : self::BROUGHT_AS_DRAFT;
        }
        $connection = $this->connections->connection();
        $connection->beginTransaction();
        try {
            $made = $this->repository->bring(
                new SessionInput(['programId'], programId: $program->id),
                new SessionPlaceInput(SessionPlaceType::Elsewhere, words: $wanted['place']),
                new SessionTimesInput($wanted['startsAt'], $wanted['endsAt']),
                $published,
                $people,
                $registered,
            );
            if ($made instanceof Refusal) {
                $connection->rollBack();
                $tally->unplaced(self::LINE_TYPE, $externalId, self::wordsOf($made));

                return false;
            }
            $sessionLink = $this->links->link($pluginId, ImportLinkType::Event, $externalId, $made->id);
            $this->keepDigest($sessionLink, $made);
            $this->registrations->place($pluginId, $made, $sessionLink, $record, $tally);
            $connection->commit();
        } catch (\Throwable $thrown) {
            $connection->rollBack();

            throw $thrown;
        }
        $tally->count(ImportOutcome::Made);
        foreach ([...self::differencesFromProgram($wanted, $program), ...$notes] as $note) {
            $tally->difference(self::LINE_TYPE, $externalId, $note);
        }
        // Told as a class published here tells them, once it is on record; a draft, or a class over, tells nobody.
        if ($published) {
            $this->tellRequests($made);
        }

        return true;
    }

    /**
     * The people a session's hosts are linked to here, in the source's order, who are to teach it, with a
     * note for each host left out: one not linked to a person here, one not on a class's program's list who
     * is not named on it already, and the hosts past {@see SessionInstructors::MOST}.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<string>  $hosts  The source's ids for its hosts, in order.
     * @param  ?ProgramDetails  $program  The session's program: a class's list a person named newly must be on; null for none yet.
     * @param  list<int>  $named  The row keys of the people named on the session already, who stay without being asked again.
     * @return array{0: list<Person>, 1: list<string>}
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
                $notes[] = "Its host {$host} is not a person here yet, so they are not named an instructor.";

                continue;
            }
            $people[$person->id] ??= $person;
            $references[$person->id] ??= $host;
        }
        if ($program !== null && $program->isClass()) {
            $listed = $this->programInstructors->listInstructors($program->key, array_keys($people));
            foreach (array_keys($people) as $key) {
                if (! in_array($key, $listed, true) && ! in_array($key, $named, true)) {
                    unset($people[$key]);
                    $notes[] = "Its host {$references[$key]} is not on the list of instructors of the program {$program->name} here, so they are not named an instructor.";
                }
            }
        }
        $people = array_values($people);
        if (count($people) > SessionInstructors::MOST) {
            $notes[] = 'It has more than '.SessionInstructors::MOST.' hosts here, so only the first '.SessionInstructors::MOST.' are its instructors.';
            $people = array_slice($people, 0, SessionInstructors::MOST);
        }

        return [$people, $notes];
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
        $shown = static fn (?Money $price): string => $price === null ? 'none' : LedgerAmounts::words($price);
        $notes = [];
        // The source has one price of each, which is held to the program's first level offered (EVT-43).
        $first = array_values(array_filter($program->pricingLevels, static fn (PricingLevelDetails $level): bool => ! $level->retired))[0] ?? null;
        foreach ([["member's price", $wanted['memberPrice'], $first?->memberPrice], ["nonmember's price", $wanted['nonmemberPrice'], $first?->nonmemberPrice]] as [$what, $source, $here]) {
            if ($source?->amount !== $here?->amount || $source?->currency !== $here?->currency) {
                $notes[] = "Its {$what} at the source, {$shown($source)}, is not its program's, {$shown($here)}. A class's prices are its program's.";
            }
        }
        if ($wanted['seats'] !== $program->seats) {
            $seats = static fn (?int $limit): string => $limit === null ? 'no limit' : (string) $limit;
            $notes[] = "Its seat limit at the source, {$seats($wanted['seats'])}, is not its program's, {$seats($program->seats)}. A class's seats are its program's.";
        }

        return $notes;
    }

    /**
     * Change a linked session to what was read, only where it differs, in one transaction: a refusal of any
     * step undoes every step of the session's and is listed as a difference. Whether it was changed here is
     * decided under the session's lock, taken first as the events part's writers take it, before anything is
     * written, so a change an admin saves while the run reads is never written over: one changed here has
     * nothing of the session written, and is counted refused and listed. What was read before the lock (its
     * program, who teaches it, its hosts) is safe to act on, since a change of who teaches it meanwhile is a
     * change here. Its registrations are brought in the same transaction, under the same lock, whether the
     * session was changed, left as changed here, or refused a change ({@see ImportedRegistrations}), since each
     * is a record of its own.
     *
     * A draft session with no instructor, as one brought with no host who can teach it is, has its hosts named
     * before it is published, and is published where the source publishes it once one of them can teach it,
     * which tells the people waiting on its program. While none can, it is not published and one line says so
     * in place of every other about its hosts, whether the source publishes it or not; and one that is over stays a draft, since a session
     * over is never published. A class the source holds a registration for is published where the source
     * publishes it, over or not and taught or not, as it would have been brought ({@see bringSession()}).
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportLink  $link  The session's link.
     * @param  Session  $session  The linked session.
     * @param  ImportedRecord  $record  The session in full.
     * @param  Wanted  $wanted  What was read.
     * @param  ?Category  $untagged  The category a session with no tag brings to its program of type event; null for none.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function change(int $pluginId, ImportLink $link, Session $session, ImportedRecord $record, array $wanted, ?Category $untagged, ImportTally $tally): void
    {
        $externalId = $record->externalId;
        $program = $this->programs->getByKeys([$session->program_id])[$session->program_id] ?? throw new \LogicException('A session names a program that is on record.');
        $named = array_map(static fn (Person $person): int => $person->id, $this->instructors->of([$session])[$session->id] ?? []);
        [$people, $notes] = $this->hostsOf($pluginId, $wanted['hosts'], $program, $named);
        $wasPublished = $session->published_at !== null;
        $untaught = $program->isClass() && ! $wasPublished && $named === [];
        $registered = $program->isClass() && $this->registrations->holdsAny($record);
        if ($untaught && $registered && $wanted['published']) {
            if ($people === []) {
                $notes[] = self::PUBLISHED_UNTAUGHT;
            }
        } elseif ($untaught && $people === []) {
            $wanted['published'] = false;
            $notes = [self::STILL_A_DRAFT];
        } elseif ($untaught && $wanted['published'] && $this->repository->isOver($session)) {
            $wanted['published'] = false;
        }
        $connection = $this->connections->connection();
        $level = $connection->transactionLevel();
        $connection->beginTransaction();
        try {
            $session = Session::query()->whereKey($session->id)->lockForUpdate()->firstOrFail();
            if ($this->changedHere($link->refresh(), $session)) {
                $tally->refused(self::LINE_TYPE, $externalId, self::CHANGED_HERE);
                $this->registrations->place($pluginId, $session, $link, $record, $tally);
                $connection->commit();

                return;
            }
            // The session's own changes are undone alone where one is refused, so its registrations are still brought.
            $connection->beginTransaction();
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
            $this->registrations->place($pluginId, $session, $link, $record, $tally);
            $connection->commit();
        } catch (\Throwable $thrown) {
            while ($connection->transactionLevel() > $level) {
                $connection->rollBack();
            }

            throw $thrown;
        }
        if ($outcome instanceof Refusal) {
            $tally->count(ImportOutcome::Unchanged);
            $tally->difference(self::LINE_TYPE, $externalId, 'It differs here, and is not changed: '.self::wordsOf($outcome));

            return;
        }
        $tally->count($outcome ? ImportOutcome::Changed : ImportOutcome::Unchanged);
        $notes = [...($followed === true ? [] : self::differencesFromProgram($wanted, $program)), ...$notes];
        // A session this run published tells the people who asked for its program, as one published here does.
        if (! $wasPublished && $wanted['published']) {
            $this->tellRequests($session);
        }
        foreach ($notes as $note) {
            $tally->difference(self::LINE_TYPE, $externalId, $note);
        }
    }

    /**
     * Bring the registrations of a linked session whose own record cannot be read as a session, in a
     * transaction of their own under the session's lock: the session is left as it is, and each registration is
     * a record of its own.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportLink  $link  The session's link.
     * @param  ImportedRecord  $record  The session in full.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function placeRegistrationsAlone(int $pluginId, ImportLink $link, ImportedRecord $record, ImportTally $tally): void
    {
        if (! $this->registrations->ready()) {
            return;
        }
        $this->connections->connection()->transaction(function () use ($pluginId, $link, $record, $tally): void {
            $session = Session::query()->whereKey($link->localId())->lockForUpdate()->first();
            if ($session !== null) {
                $this->registrations->place($pluginId, $session, $link, $record, $tally);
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
            $notes[] = 'None of its hosts can teach it here, so its instructors are left as they are.';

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
            return new Refusal(RefusalCode::InvalidArgument, 'The source shows it to its admins alone, and a published session is never taken back. Cancel it here if it should not be shown.', 'A published session is never made a draft.');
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
            $moved = $this->repository->schedule($session, new SessionSchedule($wanted['startsAt'], $wanted['endsAt'], [], new SessionPlaceInput(SessionPlaceType::Elsewhere, words: $wanted['place']), self::MOVE_REASON), true);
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
     * Whether a linked session was changed here since the import last wrote on it: the digest kept on its link
     * differs from the session's as it stands. A link with no digest, or while none can be kept, is read as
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
     * @param  array{place: string, startsAt: \DateTimeImmutable, endsAt: \DateTimeImmutable}  $wanted  What was read.
     */
    private static function sameSchedule(Session $session, array $wanted): bool
    {
        return $session->place_type === SessionPlaceType::Elsewhere && $session->place_words === $wanted['place']
            && $session->starts_at->getTimestamp() === $wanted['startsAt']->getTimestamp() && $session->ends_at->getTimestamp() === $wanted['endsAt']->getTimestamp();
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
     * or one no longer in use.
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
     * @return Wanted|string
     */
    private function wanted(ImportedRecord $record, string $currency): array|string
    {
        $fields = $record->fields;
        $start = ImportFields::moment($fields, ImportFields::STARTS_AT);
        if (! $start instanceof \DateTimeImmutable) {
            return $start === false ? 'Its start is not a moment with an offset.' : 'It gives no start.';
        }
        $end = ImportFields::moment($fields, ImportFields::ENDS_AT);
        if (! $end instanceof \DateTimeImmutable) {
            return $end === false ? 'Its end is not a moment with an offset.' : 'It gives no end.';
        }
        $place = ImportFields::text($fields, ImportFields::PLACE);
        if ($place === null) {
            return 'It gives no place.';
        }
        $audience = match (ImportFields::text($fields, ImportFields::AUDIENCE) ?? ImportFields::AUDIENCE_EVERYONE) {
            ImportFields::AUDIENCE_EVERYONE => ProgramAudience::Everyone,
            ImportFields::AUDIENCE_MEMBERS, ImportFields::AUDIENCE_ADMINS => ProgramAudience::Members,
            default => null,
        };
        if ($audience === null) {
            return 'Who it is for is not one of everyone, members and admins.';
        }
        $prices = [];
        foreach ([ImportFields::MEMBER_PRICE => 'member', ImportFields::NONMEMBER_PRICE => 'nonmember'] as $field => $who) {
            $amount = ImportFields::amount($fields, $field);
            if ($amount === false || ($amount !== null && $amount < 0)) {
                return "Its {$who}'s price is not a whole number of minor units, 0 or more.";
            }
            $prices[$who] = $amount === null ? null : new Money($amount, $currency);
        }
        $seats = ImportFields::amount($fields, ImportFields::SEAT_LIMIT);
        if ($seats === false || ($seats !== null && $seats < 1)) {
            return 'Its seat limit is not a whole number above zero.';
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
     * @param  string  $place  The words of where it is.
     * @param  array<string, ?Money>  $prices  The prices given, by whose.
     * @param  ?int  $seats  The seat limit.
     * @param  \DateTimeImmutable  $start  Its start.
     * @param  \DateTimeImmutable  $end  Its end.
     */
    private function beyondLimits(?string $title, string $description, string $place, array $prices, ?int $seats, \DateTimeImmutable $start, \DateTimeImmutable $end): ?string
    {
        $body = [
            'description' => $description,
            'place' => ['type' => SessionPlaceType::Elsewhere->value, 'words' => $place],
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
     * The drafts an import brought that the rule of publishing now publishes and that were brought before it
     * did: each class linked to a source's event, not canceled, not private and not published, that nobody is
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
