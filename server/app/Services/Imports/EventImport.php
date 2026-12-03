<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\ActorContext;
use App\Contracts\Capabilities\ImportedRecord;
use App\Contracts\EventGround\CourseBook;
use App\Contracts\EventGround\CourseInstructorList;
use App\Contracts\SettingsReader;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\CredentialType;
use App\Enums\EventGround\AgeLine;
use App\Enums\Events\EventAudience;
use App\Enums\Events\EventPlaceType;
use App\Enums\Events\EventRegistration;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Integrations\ImportType;
use App\Http\Requests\Events\EventFields;
use App\Listeners\Registrations\TellRegistrationsOfMovedEvent;
use App\Models\EventCategories\EventCategory;
use App\Models\Events\Event;
use App\Models\Events\EventInstructor;
use App\Models\Events\EventMeeting;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Services\ClassRequests\ClassRequests;
use App\Services\Events\EventBook;
use App\Services\Events\EventInstructors;
use App\Services\Events\EventRules;
use App\Support\Audit\Actor;
use App\Support\Documents\DocumentText;
use App\Support\EventGround\CourseFacts;
use App\Support\Events\EventFacts;
use App\Support\Events\EventInput;
use App\Support\Events\EventPlaceInput;
use App\Support\Events\EventSchedule;
use App\Support\Events\MeetingInput;
use App\Support\Events\PricingLevelFacts;
use App\Support\Events\PricingLevelInput;
use App\Support\Imports\CourseNameMatch;
use App\Support\Imports\ImportEventsRead;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportSettings;
use App\Support\Imports\ImportTally;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\PublicIdGenerator;
use App\Support\Refusal;
use App\Support\System\SystemSettings;
use Illuminate\Contracts\Validation\Factory as ValidationFactory;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Brings a source's events as live events here (docs/design.md MIG-6, MIG-22, MIG-23, MIG-25, EVT-1, EVT-6,
 * EVT-11, EVT-18, EVT-28, EVT-29, CERT-11): each event the source gives is made, or changed where it is
 * linked already, through the events part's writer, {@see EventBook}, and nowhere else. A person registers
 * and pays here, while the source may still take registrations for the same event.
 *
 * Which events are classes is the source's setting ({@see ImportSettings::GENERAL_EVENT_TAGS}, MIG-2): an
 * event that carries a tag it lists as marking a general event, or no tag at all, is a general event; every
 * other is a class of the course {@see CourseImport::courseFor()} finds by its whole title, or makes from the
 * event first, in a transaction of its own, where no course in use has the title, so the event is a class in
 * the run that makes its course. Of the source's fields a class takes its meetings, its place and whether it
 * is published: its title, categories, who can come, whether agreements are asked, prices, materials fee and
 * seats are its course's, read from the course at each moment, and its tags bring no category of its own.
 * Where the source's member's price, nonmember's price or seat limit differs from the course's, each
 * difference is listed with both values, since the course is this system's record and the import changes it
 * no more once it is made. A class keeps nothing of the source's description: no description, no note and no
 * picture is written on it, and nothing is listed for it, since a class has no text of its own (EVT-1) and
 * its note is the events role's word for that one class, which a copy of the course's text would only
 * repeat. A class needs an instructor from its course's list to be published (EVT-18, CERT-11), so one none
 * of whose hosts is on that list is brought as a draft with no instructor, with its registrations, and
 * listed so; the run that first finds one of its hosts on the list names them and publishes it where the
 * source publishes it, and one over by then stays a draft. A host not on the list is listed and not named. A
 * class is made with its hosts named and published where the source shows it to everyone or to members,
 * whether its meetings are over or not, as a general event is, in one call of the events part
 * ({@see EventBook::bring()}), so a refusal of any step writes nothing: a class of the past is the history
 * its registrations are brought to, and a draft is seen by nobody. Only a whole title names a course: a part
 * of one is not the name, and a class of the wrong course would sell at its price and grant its
 * certification. An event whose title only holds a course's name beside other words, or matches more than
 * one course the import did not make, is a general event, and every whole run lists each such linked
 * general event and counts it on the comparison, with the linked general events by the tags that mark them
 * and those with no tag ({@see listUnmatched()}). An event keeps the type it was first brought as: a general
 * event that a later run finds matching one course stays one and is listed on every whole run, since an
 * event's course is named when it is made and never changes once it is published, and its registrations,
 * here and brought, were taken at its own prices and seats, which a course would change under the people
 * who paid. A class whose course is later renamed or retired stays a class of it.
 *
 * Each host is the source's id for a person. The event's instructors are set whole to the people those
 * ids are linked to here ({@see EventInstructors::set()}, which sends nothing); a host not linked to a
 * person here is listed, the first {@see EventInstructors::MOST} are taken and one more is listed. A host is
 * an instructor of the event, never a seat, and their registration's code is never read (MIG-6). The
 * relationship `instructor` gives them what EVT-11 gives an instructor of an event registered for here,
 * the roster and the marks, for as long as EVT-11 says, and nothing more. A linked class's hosts are set
 * whole by each run that reads it in full, keeping one named already and naming a new one only from the
 * course's list; a refusal leaves them as they are and is listed with its words.
 *
 * An event changed here is left (MIG-25): each event's link keeps a digest of what the import last wrote
 * on it ({@see digestsOf()}), which holds who teaches it by their rows, so merging an instructor here is not
 * a change, but where both people merged taught the event it is read as one and the event is left, and a run that reads a linked event in full whose digest here differs, worked
 * out under the event's lock before anything is written, leaves it as it is, counts it refused and lists it, as the people import leaves a person who signs in here. An
 * event canceled here is changed here. A link with no digest yet is read as not changed, and the run
 * writes one. While the digest cannot be kept, none is, and every linked event is brought up to date.
 *
 * A general event has the source's title, description and meetings. Its place is always a
 * place elsewhere, with the source's words: no area is named, held or opened, since the source's place is
 * free text. Who it is for is the source's: for everyone, or for members; one the source shows to its
 * admins alone is made a draft for members, never published. How a person comes is {@see registrationOf()}.
 * Its seat limit is the source's, and none given is no limit. Its categories are those its tags bring
 * ({@see ImportedEventCategories}), and one more than an event names is listed as a difference; an event
 * with no tag is in the category the source's setting names ({@see ImportSettings::UNTAGGED_EVENT_CATEGORY}),
 * and is not placed where it names none. A value the operation's own
 * limits would refuse ({@see EventFields}), an event with no end, no place, no meeting or no category left,
 * and any refusal of the events part, list the event not placed, with the words of the limit or refusal.
 *
 * Taken where the design is silent: everything else an event has (whether agreements are asked, the guest limit, the refund
 * terms, the waiting list, what its registrations open) is what a new general event takes when nothing is
 * sent, so a registration made here follows this system's terms; and an imported event that is published is
 * published at the moment of the run that makes it, as calendars do, since the source gives no moment of
 * publishing and the import claims nothing it did not see.
 *
 * A linked event read in full is compared with what was read, and only what differs is changed, with the
 * events part's change of facts, of times and place (a move gives the reason that it moved in the old
 * member system) and publishing. Nothing different is unchanged. A refusal of any of them changes nothing
 * of that event and is listed as a difference, as is a published event the source now shows to its admins
 * alone, since a published event is never taken back, and one still to come that would lose a price it
 * needs. An event made here, never linked, is never touched.
 *
 * Each registration the source holds for an event read in full is brought after the event, in the event's
 * transaction and under its lock, as a real registration here, paid or owed in the old member system and
 * charged nothing here ({@see ImportedRegistrations}).
 *
 * Everything is written as the import, so nothing is announced and nobody is posted to or charged (MIG-22,
 * MIG-23): no hook of the event's, no outside listing, no chat post and no webhook. A run tells anybody two
 * things. A class it publishes, by bringing it or by a later run that publishes it, tells the people with an
 * open request for its course as a class published here does ({@see ClassRequests::scheduled()}): each request
 * ends as scheduled with its own hook, as the system and not as the import, since a request is made here and
 * is no record the run brings, and its person is told once, so a later run of the same class tells nobody again, and a
 * class that is over or canceled when it arrives, a draft and a private one tell nobody. And a
 * move: where a run moves a linked event that had not ended, by its times before the move, the people who
 * registered for it here are sent the notice a move by an admin sends them
 * ({@see TellRegistrationsOfMovedEvent::tell()}), in the move's own transaction, a class's as a general
 * event's. Those whose registrations an import brought are told nothing by the run, since the source tells
 * its own registrants; a move made by an admin here tells them as it tells everyone. One a run brings is
 * brought after the move, at the times it now has. A move of an event that had ended tells nobody, an event
 * with no registration tells nobody, and naming a host
 * as an instructor tells nobody. From a source that gives outlines, what is kept of each event read in full is the last
 * moment its outline gives, with whether it was brought ({@see ImportedDocuments}). A brought event keeps it
 * only from a run that began to read after that moment, so an ended event that was brought is read in full
 * once after it ends, and again only when the source moves its end. An event not placed keeps it whether it
 * has ended or not: it is still read in full on every run, but after the others. While a link cannot name an
 * event, no event is read.
 *
 * @phpstan-type Wanted array{title: ?string, description: string, place: string, audience: EventAudience, published: bool, memberPrice: ?Money, nonmemberPrice: ?Money, seats: ?int, meetings: list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>, tags: list<string>, hosts: list<string>}
 */
final readonly class EventImport
{
    /** The type a run's lines name an event by. */
    private const string LINE_TYPE = 'events';

    /** Why a published event moved, as people read it. */
    public const string MOVE_REASON = 'Moved in the old member system.';

    /** What the run lists of a linked event changed here, which it leaves. */
    public const string CHANGED_HERE = 'It was changed here, so the import leaves it as it is.';

    /** What the run lists of a class brought as a draft because none of its hosts can teach it here. */
    public const string BROUGHT_AS_DRAFT = 'Brought as a draft: none of its hosts is a person here yet, so it has no instructor.';

    /** What the run lists of such a draft while none of its hosts can teach it yet, in place of any other line about its hosts. */
    public const string STILL_A_DRAFT = 'Still a draft: it needs an instructor.';

    /**
     * @param  ConnectionResolverInterface  $connections  The transaction each event is placed in. Its default connection is asked at each call.
     * @param  ImportLinks  $links  The link of each event brought.
     * @param  ImportLinkColumns  $columns  Whether a link can name an event.
     * @param  ImportedDocuments  $documents  What is kept of each event read in full.
     * @param  EventBook  $book  The events part's writer.
     * @param  ImportedEventCategories  $categories  The categories a general event's tags bring.
     * @param  SettingsReader  $settings  The organization's currency, the tags that mark a general event and the category of an event with no tag.
     * @param  ValidationFactory  $validation  Holds what is read to the operation's own limits.
     * @param  TellRegistrationsOfMovedEvent  $moves  Tells the people who registered here for an event a run moves.
     * @param  PublicIdGenerator  $ids  Tells one move from another, so each person is told of it once.
     * @param  CourseNameMatch  $match  The course an event's title names.
     * @param  CourseBook  $courses  That course's facts.
     * @param  CourseInstructorList  $courseInstructors  Which hosts are on that course's list of instructors.
     * @param  EventInstructors  $instructors  Who teaches each event.
     * @param  EventRules  $rules  The one reader of an event's prices and seats.
     * @param  ImportedRegistrations  $registrations  Brings the registrations of each event.
     * @param  ClassRequests  $requests  Tells the people who asked for a course of a class of it the run publishes.
     * @param  ActorContext  $actors  The run's actor, under which the requests are ended as the system.
     * @param  CourseImport  $courseImport  The course an event that is a class is of, made where none exists.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ImportLinks $links,
        private ImportLinkColumns $columns,
        private ImportedDocuments $documents,
        private EventBook $book,
        private ImportedEventCategories $categories,
        private SettingsReader $settings,
        private ValidationFactory $validation,
        private TellRegistrationsOfMovedEvent $moves,
        private PublicIdGenerator $ids,
        private CourseNameMatch $match,
        private CourseBook $courses,
        private CourseInstructorList $courseInstructors,
        private EventInstructors $instructors,
        private EventRules $rules,
        private ImportedRegistrations $registrations,
        private ClassRequests $requests,
        private ActorContext $actors,
        private CourseImport $courseImport,
    ) {}

    /**
     * Whether a link can name an event, and so whether a run reads events.
     */
    public function ready(): bool
    {
        return $this->columns->linksEvents();
    }

    /**
     * Of the events a source's list gives as outlines, the source's ids of those to read in full, in the
     * order they are read: first those not linked here that no run has read in full and failed to place,
     * so each run that reads one group brings events it has not brought before until none is left; then the
     * linked ones, which an event still to come is on every run; last those not linked here that an earlier
     * run read in full and did not place, so events the source keeps giving that cannot be placed never hold
     * the others back. In each, those not ended when the run began to read come first, by their start, then
     * the ended ones, newest first. An event is read in full where it gives an end and has nothing kept, or
     * its kept moment differs from the end it gives now, or it was not brought, or it had not ended when the
     * run began to read. One that gives no end is never read in full.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<ImportedRecord>  $listed  Every event as the source's list shows it.
     * @param  \DateTimeImmutable  $began  When the run began to read.
     * @return list<string>
     */
    public function toReadInFull(int $pluginId, array $listed, \DateTimeImmutable $began): array
    {
        $kept = $this->documents->keptRowsOf($pluginId, ImportType::Events);
        $linked = $this->links->linkedAmong($pluginId, ImportLinkType::Event, array_map(static fn (ImportedRecord $record): string => $record->outsideId, $listed));
        $order = [];
        foreach ($listed as $record) {
            $end = ImportFields::moment($record->fields, ImportFields::ENDS_AT);
            if (! $end instanceof \DateTimeImmutable) {
                continue;
            }
            $start = ImportFields::moment($record->fields, ImportFields::STARTS_AT);
            $start = $start instanceof \DateTimeImmutable ? $start : $end;
            $row = $kept[$record->outsideId] ?? null;
            $over = $end <= $began;
            if ($row !== null && $row['moment'] === ImportedDocuments::momentOf($end) && $row['brought'] && $over) {
                continue;
            }
            $tier = match (true) {
                isset($linked[$record->outsideId]) => 1,
                $row !== null && ! $row['brought'] => 2,
                default => 0,
            };
            $order[] = [$record->outsideId, $tier, $over, $start];
        }
        usort($order, static fn (array $a, array $b): int => [$a[1], $a[2]] <=> [$b[1], $b[2]] ?: ($a[2] ? $b[3] <=> $a[3] : $a[3] <=> $b[3]));

        return array_map(static fn (array $one): string => $one[0], $order);
    }

    /**
     * Place every event a whole run read: each read in full is made or changed, each that waits for a read
     * in full is counted, and one whose list gives no end is listed not placed. Each event is placed in a
     * transaction of its own. From a source that gives outlines, each read in full is kept as read: one
     * ended when the run began, with whether it was brought; one still to come and not placed, as not
     * brought, which puts it after the others the next time; and one still to come that is placed keeps
     * nothing, so it is read in full once more after it ends.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name, which its settings are kept under.
     * @param  ImportEventsRead  $read  What was read of the source's events.
     * @param  ImportTally  $tally  What the run has done.
     */
    public function placeAll(int $pluginId, string $sourceName, ImportEventsRead $read, ImportTally $tally): void
    {
        $currency = $this->settings->text(SystemSettings::ORGANIZATION_CURRENCY);
        $general = $this->generalTags($sourceName);
        $untagged = $this->untaggedCategory($sourceName);
        $toBring = 0;
        $kept = $read->fromOutlines ? $this->documents->keptRowsOf($pluginId, ImportType::Events) : [];
        foreach ($read->listed as $record) {
            $tally->read(ImportType::Events, $record->outsideId);
            self::countAtSource($record, $tally);
            $end = ImportFields::moment($record->fields, ImportFields::ENDS_AT);
            if (! $end instanceof \DateTimeImmutable) {
                $tally->unplaced(self::LINE_TYPE, $record->outsideId, $end === false ? 'Its end is not a moment with an offset.' : 'It gives no end.');

                continue;
            }
            $full = $read->full[$record->outsideId] ?? null;
            if ($full === null) {
                $toBring += isset($read->waiting[$record->outsideId]) ? 1 : 0;

                continue;
            }
            $brought = $this->place($pluginId, $sourceName, $full, $currency, $general, $untagged, $tally);
            if (! $read->fromOutlines) {
                continue;
            }
            if ($end < $read->began || ! $brought) {
                $this->connections->connection()->transaction(function () use ($pluginId, $record, $end, $brought): void {
                    $this->documents->keep($pluginId, ImportType::Events, $record->outsideId, $end, $brought);
                });
            } elseif (isset($kept[$record->outsideId])) {
                $this->connections->connection()->transaction(function () use ($pluginId, $record): void {
                    $this->documents->forget($pluginId, ImportType::Events, $record->outsideId);
                });
            }
        }
        $tally->eventsRead($read->fromOutlines, $toBring);
        $this->listUnmatched($pluginId, $read, $general, $tally);
        if ($this->registrations->ready()) {
            $this->registrations->passOverEveryEndedBefore($pluginId);
        }
    }

    /**
     * Add to the run's comparison what the source says of one event as its list shows it: how many are
     * registered for it, its count where it gives one and otherwise its registrations not canceled, and how
     * many were checked in at it, none where it gives no count.
     *
     * @param  ImportedRecord  $record  The event, as an outline or in full.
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
        $tally->eventCounts($registered, is_int($checkedIn) ? $checkedIn : 0);
    }

    /**
     * List and count, on every whole run, each linked general event of the source whose title, as the run
     * read it, matches more than one course the import did not make, or no course whole but holds a
     * course's name, and list one that now matches exactly one, so an admin sees what did not match on
     * every run and not only on the run that brought it; and count them by the tags they carry that mark a
     * general event, and those with no tag. It is worked out from what the run read, with one read of the
     * linked events and the same few statements for their digests however many there are. A general event
     * an admin has since made a class of, or changed here, is neither listed nor counted, since this system
     * is in charge of it.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportEventsRead  $read  What was read of the source's events.
     * @param  array<string, string>  $general  The tags that mark a general event, by the tag as it is compared.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function listUnmatched(int $pluginId, ImportEventsRead $read, array $general, ImportTally $tally): void
    {
        $titles = [];
        $tags = [];
        foreach ($read->listed as $record) {
            $fields = ($read->full[$record->outsideId] ?? $record)->fields;
            $titles[$record->outsideId] = ImportFields::text($fields, ImportFields::TITLE);
            $tags[$record->outsideId] = [];
            for ($index = 0; array_key_exists(ImportFields::tagField($index), $fields); $index++) {
                $tag = ImportFields::text($fields, ImportFields::tagField($index));
                if ($tag !== null) {
                    $tags[$record->outsideId][] = $tag;
                }
            }
        }
        $links = $this->links->linksAmong($pluginId, ImportLinkType::Event, array_map(strval(...), array_keys($titles)));
        $eventKeys = array_values(array_filter(array_map(static fn (ImportLink $link): ?int => $link->event_id, $links), static fn (?int $key): bool => $key !== null));
        if ($eventKeys === []) {
            return;
        }
        $events = Event::query()->whereKey($eventKeys)->whereNull('course_id')->get()->keyBy('id')->all();
        $kept = $this->columns->keepsDigest();
        $digests = $kept ? $this->digestsOf(array_values($events)) : [];
        $matches = $this->match->ofEach(array_intersect_key($titles, $links));
        foreach ($matches as $outsideId => $match) {
            $link = $links[$outsideId];
            $event = $link->event_id === null ? null : ($events[$link->event_id] ?? null);
            if ($event === null || ($kept && self::differs($link, $digests[$event->id]))) {
                continue;
            }
            $reference = (string) $outsideId;
            $carried = self::generalTagsOf($tags[$outsideId] ?? [], $general);
            if ($carried !== [] || ($tags[$outsideId] ?? []) === []) {
                $tally->generalEvent($carried);
            }
            $whole = $match['whole'];
            if (count($whole) > 1) {
                $own = $this->courseImport->personMade($pluginId, array_map(strval(...), array_keys($whole)));
                $whole = count($own) === 1 ? [$own[0] => $whole[$own[0]]] : array_intersect_key($whole, array_flip($own === [] ? array_keys($whole) : $own));
            }
            if (count($whole) === 1) {
                $tally->difference(self::LINE_TYPE, $reference, 'It now matches the course '.reset($whole).'. An event brought as a general event stays one.');
            } elseif ($whole !== []) {
                $tally->courseMatch(false);
                $tally->difference(self::LINE_TYPE, $reference, 'It matches more than one course: '.implode(', ', $whole).'.');
            } elseif ($match['inParts'] !== []) {
                $tally->courseMatch(true);
                $names = $match['inParts'];
                $tally->difference(self::LINE_TYPE, $reference, (count($names) === 1 ? 'Its title holds the name of ' : 'Its title holds the names of ').implode(', ', $names).'; it was left a general event.');
            }
        }
    }

    /**
     * How a person comes to an event the import brings: where either price is given, they register here,
     * and a price not given is not offered; where neither is, nobody registers.
     *
     * @param  ?int  $memberPrice  The member's price given, in minor units; null for none.
     * @param  ?int  $nonmemberPrice  The nonmember's price given, in minor units; null for none.
     */
    private static function registrationOf(?int $memberPrice, ?int $nonmemberPrice): EventRegistration
    {
        return $memberPrice !== null || $nonmemberPrice !== null ? EventRegistration::Here : EventRegistration::None;
    }

    /**
     * Place one event read in full: make it where it is not linked, change it where it is, and leave it
     * where it was changed here. One not linked that carries a tag marking a general event, or no tag, is
     * made a general event; any other is made a class of the course {@see CourseImport::courseFor()} finds
     * or makes first, in a transaction of its own, or a general event where that says it is one after all.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name.
     * @param  ImportedRecord  $record  The event in full.
     * @param  string  $currency  The organization's currency.
     * @param  array<string, string>  $general  The tags that mark a general event, as the setting has them, by the tag as it is compared.
     * @param  ?EventCategory  $untagged  The category an event with no tag is given; null for none.
     * @param  ImportTally  $tally  What the run has done.
     * @return bool Whether the event is linked here once it is placed.
     */
    private function place(int $pluginId, string $sourceName, ImportedRecord $record, string $currency, array $general, ?EventCategory $untagged, ImportTally $tally): bool
    {
        $wanted = $this->wanted($record, $currency);
        $link = $this->links->find($pluginId, ImportLinkType::Event, $record->outsideId);
        if (is_string($wanted)) {
            if ($link === null) {
                $tally->unplaced(self::LINE_TYPE, $record->outsideId, $wanted);
            } else {
                $tally->count(ImportOutcome::Unchanged);
                $tally->difference(self::LINE_TYPE, $record->outsideId, $wanted);
                $this->placeRegistrationsAlone($pluginId, $link, $record, $tally);
            }

            return $link !== null;
        }
        $event = $link === null ? null : Event::query()->whereKey($link->localId())->first();
        if ($event === null) {
            if (self::generalTagsOf($wanted['tags'], $general) !== [] || $wanted['tags'] === []) {
                return $this->bring($pluginId, $record, $wanted, $untagged, $tally);
            }
            [$hosts] = $this->hostsOf($pluginId, $wanted['hosts'], null, []);
            $course = $this->courseImport->courseFor($pluginId, $sourceName, $record->outsideId, $wanted, $hosts, $tally);
            if (is_string($course)) {
                $tally->unplaced(self::LINE_TYPE, $record->outsideId, $course);

                return false;
            }

            return $course === null
                ? $this->bring($pluginId, $record, $wanted, $untagged, $tally)
                : $this->bringClass($pluginId, $record, $wanted, $course, $tally);
        }
        $this->change($pluginId, $link, $event, $record, $wanted, $currency, $untagged, $tally);

        return true;
    }

    /**
     * Make a general event not linked yet, with its categories and its instructors, and link it, in one
     * transaction, the instructors named by the events part as it makes it: a refusal undoes every category
     * made for it. What its title matches is listed with the other linked events ({@see listUnmatched()}).
     * Its registrations are brought in the same transaction ({@see ImportedRegistrations}).
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportedRecord  $record  The event in full.
     * @param  Wanted  $wanted  What was read.
     * @param  ?EventCategory  $untagged  The category an event with no tag is given; null for none.
     * @param  ImportTally  $tally  What the run has done.
     * @return bool Whether it was made.
     */
    private function bring(int $pluginId, ImportedRecord $record, array $wanted, ?EventCategory $untagged, ImportTally $tally): bool
    {
        $outsideId = $record->outsideId;
        [$people, $notes] = $this->hostsOf($pluginId, $wanted['hosts'], null, []);
        $connection = $this->connections->connection();
        $connection->beginTransaction();
        try {
            [$categories, $categoryNotes] = $this->categoriesFor($wanted['tags'], $untagged);
            if ($categories === []) {
                $connection->rollBack();
                $tally->unplaced(self::LINE_TYPE, $outsideId, 'It has no tag, and an event here names at least one category.');

                return false;
            }
            $made = $this->book->bring(
                $this->input($wanted, $categories, ['title', 'description', 'categoryIds', 'whoCanCome', 'registration', 'seats', 'pricingLevels']),
                new EventPlaceInput(EventPlaceType::Elsewhere, words: $wanted['place']),
                array_map(static fn (array $span): MeetingInput => new MeetingInput(null, $span[0], $span[1]), $wanted['meetings']),
                $wanted['published'],
                $people,
            );
            if ($made instanceof Refusal) {
                $connection->rollBack();
                $tally->unplaced(self::LINE_TYPE, $outsideId, self::wordsOf($made));

                return false;
            }
            $eventLink = $this->links->link($pluginId, ImportLinkType::Event, $outsideId, $made->id);
            $this->keepDigest($eventLink, $made);
            $this->registrations->place($pluginId, $made, $eventLink, $record, $tally);
            $connection->commit();
        } catch (\Throwable $thrown) {
            $connection->rollBack();

            throw $thrown;
        }
        $tally->count(ImportOutcome::Made);
        foreach ([...$categoryNotes, ...$notes] as $note) {
            $tally->difference(self::LINE_TYPE, $outsideId, $note);
        }

        return true;
    }

    /**
     * Make a class of its course, not linked yet, with its hosts on the course's list named its instructors
     * and published where the source publishes it, over or not, in one call of the events part and one
     * transaction, so a refusal of any step writes nothing. One none of whose hosts is on that list is
     * brought as a draft with no instructor, listed so, which a later run publishes once one of its hosts
     * can teach it ({@see change()}). Its registrations are brought in the same transaction
     * ({@see ImportedRegistrations}).
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportedRecord  $record  The event in full.
     * @param  Wanted  $wanted  What was read.
     * @param  CourseFacts  $course  Its course.
     * @param  ImportTally  $tally  What the run has done.
     * @return bool Whether it was made.
     */
    private function bringClass(int $pluginId, ImportedRecord $record, array $wanted, CourseFacts $course, ImportTally $tally): bool
    {
        $outsideId = $record->outsideId;
        [$people, $notes] = $this->hostsOf($pluginId, $wanted['hosts'], $course, []);
        $published = $wanted['published'] && $people !== [];
        if ($people === []) {
            $notes[] = self::BROUGHT_AS_DRAFT;
        }
        $connection = $this->connections->connection();
        $connection->beginTransaction();
        try {
            $made = $this->book->bring(
                new EventInput(['courseId'], courseId: $course->id),
                new EventPlaceInput(EventPlaceType::Elsewhere, words: $wanted['place']),
                array_map(static fn (array $span): MeetingInput => new MeetingInput(null, $span[0], $span[1]), $wanted['meetings']),
                $published,
                $people,
            );
            if ($made instanceof Refusal) {
                $connection->rollBack();
                $tally->unplaced(self::LINE_TYPE, $outsideId, self::wordsOf($made));

                return false;
            }
            $eventLink = $this->links->link($pluginId, ImportLinkType::Event, $outsideId, $made->id);
            $this->keepDigest($eventLink, $made);
            $this->registrations->place($pluginId, $made, $eventLink, $record, $tally);
            $connection->commit();
        } catch (\Throwable $thrown) {
            $connection->rollBack();

            throw $thrown;
        }
        $tally->count(ImportOutcome::Made);
        foreach ([...self::differencesFromCourse($wanted, $course), ...$notes] as $note) {
            $tally->difference(self::LINE_TYPE, $outsideId, $note);
        }
        // Told as a class published here tells them, once it is on record; a draft, or a class over, tells nobody.
        if ($published) {
            $this->tellRequests($made);
        }

        return true;
    }

    /**
     * The people an event's hosts are linked to here, in the source's order, who are to teach it, with a
     * note for each host left out: one not linked to a person here, one not on a class's course's list who
     * is not named on it already, and the hosts past {@see EventInstructors::MOST}.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<string>  $hosts  The source's ids for its hosts, in order.
     * @param  ?CourseFacts  $course  A class's course, whose list a person named newly must be on; null for a general event.
     * @param  list<int>  $named  The row keys of the people named on the event already, who stay without being asked again.
     * @return array{0: list<Person>, 1: list<string>}
     */
    private function hostsOf(int $pluginId, array $hosts, ?CourseFacts $course, array $named): array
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
        if ($course !== null) {
            $listed = $this->courseInstructors->instructorsAmong($course->key, array_keys($people));
            foreach (array_keys($people) as $key) {
                if (! in_array($key, $listed, true) && ! in_array($key, $named, true)) {
                    unset($people[$key]);
                    $notes[] = "Its host {$references[$key]} is not on the list of instructors of the course {$course->name} here, so they are not named an instructor.";
                }
            }
        }
        $people = array_values($people);
        if (count($people) > EventInstructors::MOST) {
            $notes[] = 'It has more than '.EventInstructors::MOST.' hosts here, so only the first '.EventInstructors::MOST.' are its instructors.';
            $people = array_slice($people, 0, EventInstructors::MOST);
        }

        return [$people, $notes];
    }

    /**
     * What the run lists of a class whose source differs from its course in a member's price, a
     * nonmember's price or a seat limit, each with both values: the course is this system's record, and the
     * import never writes it.
     *
     * @param  Wanted  $wanted  What was read.
     * @param  CourseFacts  $course  The class's course.
     * @return list<string>
     */
    private static function differencesFromCourse(array $wanted, CourseFacts $course): array
    {
        $shown = static fn (?Money $price): string => $price === null ? 'none' : LedgerAmounts::words($price);
        $notes = [];
        // The source has one price of each, which is held to the course's first level offered (EVT-43).
        $first = array_values(array_filter($course->pricingLevels, static fn (PricingLevelFacts $level): bool => ! $level->retired))[0] ?? null;
        foreach ([["member's price", $wanted['memberPrice'], $first?->memberPrice], ["nonmember's price", $wanted['nonmemberPrice'], $first?->nonmemberPrice]] as [$what, $source, $here]) {
            if ($source?->amount !== $here?->amount || $source?->currency !== $here?->currency) {
                $notes[] = "Its {$what} at the source, {$shown($source)}, is not its course's, {$shown($here)}. A class's prices are its course's.";
            }
        }
        if ($wanted['seats'] !== $course->seats) {
            $seats = static fn (?int $limit): string => $limit === null ? 'no limit' : (string) $limit;
            $notes[] = "Its seat limit at the source, {$seats($wanted['seats'])}, is not its course's, {$seats($course->seats)}. A class's seats are its course's.";
        }

        return $notes;
    }

    /**
     * Change a linked event to what was read, only where it differs, in one transaction: a refusal of any
     * step undoes every step of the event's and is listed as a difference. Whether it was changed here is
     * decided under the event's lock, taken first as the events part's writers take it, before anything is
     * written, so a change an admin saves while the run reads is never written over: one changed here has
     * nothing of the event written, and is counted refused and listed. What was read before the lock (its
     * course, who teaches it, its hosts) is safe to act on, since a change of who teaches it meanwhile is a
     * change here. Its registrations are brought in the same transaction, under the same lock, whether the
     * event was changed, left as changed here, or refused a change ({@see ImportedRegistrations}), since each
     * is a record of its own.
     *
     * A draft class with no instructor, as one brought with no host who can teach it is, has its hosts named
     * before it is published, and is published where the source publishes it once one of them can teach it,
     * which tells the people waiting on its course. While none can, it is not published and one line says so
     * in place of every other about its hosts, whether the source publishes it or not; and one whose meetings are over stays a draft, since an event
     * over is never published.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportLink  $link  The event's link.
     * @param  Event  $event  The linked event.
     * @param  ImportedRecord  $record  The event in full.
     * @param  Wanted  $wanted  What was read.
     * @param  string  $currency  The organization's currency.
     * @param  ?EventCategory  $untagged  The category a general event with no tag is given; null for none.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function change(int $pluginId, ImportLink $link, Event $event, ImportedRecord $record, array $wanted, string $currency, ?EventCategory $untagged, ImportTally $tally): void
    {
        $outsideId = $record->outsideId;
        $course = $event->course_id === null ? null : ($this->courses->byKeys([$event->course_id])[$event->course_id] ?? throw new \LogicException('A class names a course that is on record.'));
        $named = array_map(static fn (Person $person): int => $person->id, $this->instructors->of([$event])[$event->id] ?? []);
        [$people, $notes] = $this->hostsOf($pluginId, $wanted['hosts'], $course, $named);
        $wasPublished = $event->published_at !== null;
        $untaught = $course !== null && ! $wasPublished && $named === [];
        if ($untaught && $people === []) {
            $wanted['published'] = false;
            $notes = [self::STILL_A_DRAFT];
        } elseif ($untaught && $wanted['published'] && $this->book->isOver($this->book->meetingsOf([$event])[$event->id] ?? [])) {
            $wanted['published'] = false;
        }
        $connection = $this->connections->connection();
        $level = $connection->transactionLevel();
        $connection->beginTransaction();
        try {
            $event = Event::query()->whereKey($event->id)->lockForUpdate()->firstOrFail();
            if ($this->changedHere($link->refresh(), $event)) {
                $tally->refused(self::LINE_TYPE, $outsideId, self::CHANGED_HERE);
                $this->registrations->place($pluginId, $event, $link, $record, $tally);
                $connection->commit();

                return;
            }
            // The event's own changes are undone alone where one is refused, so its registrations are still brought.
            $connection->beginTransaction();
            if ($course === null) {
                [$categories, $categoryNotes] = $this->categoriesFor($wanted['tags'], $untagged);
                $outcome = $categories === []
                    ? new Refusal(RefusalCode::Malformed, 'It has no tag, and an event here names at least one category.', 'Every tag of the event brings no category here.')
                    : $this->changed($event, $wanted, $categories, $currency);
                $notes = [...$categoryNotes, ...$notes];
            } elseif ($untaught) {
                // Its hosts are named first, since a class is published only with someone named to teach it (EVT-18).
                $taught = $this->taught($event, $people, $named, $course, $notes);
                $outcome = $taught instanceof Refusal ? $taught : $this->changed($event, $wanted, null, $currency);
                $outcome = $outcome instanceof Refusal ? $outcome : ($outcome || $taught);
            } else {
                $outcome = $this->changed($event, $wanted, null, $currency);
            }
            if (! $outcome instanceof Refusal && ! $untaught) {
                $taught = $this->taught($event, $people, $named, $course, $notes);
                $outcome = $taught instanceof Refusal ? $taught : ($outcome || $taught);
            }
            if ($outcome instanceof Refusal) {
                $connection->rollBack();
            } else {
                $this->keepDigest($link, $event);
                $connection->commit();
            }
            $this->registrations->place($pluginId, $event, $link, $record, $tally);
            $connection->commit();
        } catch (\Throwable $thrown) {
            while ($connection->transactionLevel() > $level) {
                $connection->rollBack();
            }

            throw $thrown;
        }
        if ($outcome instanceof Refusal) {
            $tally->count(ImportOutcome::Unchanged);
            $tally->difference(self::LINE_TYPE, $outsideId, 'It differs here, and is not changed: '.self::wordsOf($outcome));

            return;
        }
        $tally->count($outcome ? ImportOutcome::Changed : ImportOutcome::Unchanged);
        if ($course !== null) {
            $notes = [...self::differencesFromCourse($wanted, $course), ...$notes];
            // A class this run published tells the people who asked for its course, as one published here does.
            if (! $wasPublished && $wanted['published']) {
                $this->tellRequests($event);
            }
        }
        foreach ($notes as $note) {
            $tally->difference(self::LINE_TYPE, $outsideId, $note);
        }
    }

    /**
     * Bring the registrations of a linked event whose own record cannot be read as an event, in a
     * transaction of their own under the event's lock: the event is left as it is, and each registration is
     * a record of its own.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  ImportLink  $link  The event's link.
     * @param  ImportedRecord  $record  The event in full.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function placeRegistrationsAlone(int $pluginId, ImportLink $link, ImportedRecord $record, ImportTally $tally): void
    {
        if (! $this->registrations->ready()) {
            return;
        }
        $this->connections->connection()->transaction(function () use ($pluginId, $link, $record, $tally): void {
            $event = Event::query()->whereKey($link->localId())->lockForUpdate()->first();
            if ($event !== null) {
                $this->registrations->place($pluginId, $event, $link, $record, $tally);
            }
        });
    }

    /**
     * Set a linked event's instructors whole to its hosts, in the open transaction, where they differ. A
     * class whose hosts name nobody to teach it keeps those it has, with a note, since a class is taught.
     *
     * @param  Event  $event  The event.
     * @param  list<Person>  $people  Who its hosts are here, as {@see hostsOf()} found them.
     * @param  list<int>  $named  The row keys of those named on it now.
     * @param  ?CourseFacts  $course  A class's course; null for a general event.
     * @param  list<string>  $notes  The notes listed for it, to which one is added for a class left as it is.
     * @return bool|Refusal Whether they changed; the refusal of setting them.
     */
    private function taught(Event $event, array $people, array $named, ?CourseFacts $course, array &$notes): bool|Refusal
    {
        $wanted = array_map(static fn (Person $person): int => $person->id, $people);
        $sorted = $wanted;
        $had = $named;
        sort($sorted);
        sort($had);
        if ($sorted === $had) {
            return false;
        }
        if ($course !== null && $people === []) {
            $notes[] = 'None of its hosts can teach it here, so its instructors are left as they are.';

            return false;
        }
        $set = $this->instructors->set($event, $people);

        return $set instanceof Refusal ? $set : true;
    }

    /**
     * Make each change a linked event needs, in the open transaction: a general event's facts, its times
     * and place, and its publishing, each only where it differs. A class is sent none of its course's
     * facts.
     *
     * @param  Event  $event  The linked event.
     * @param  Wanted  $wanted  What was read.
     * @param  ?list<EventCategory>  $categories  The categories a general event's tags bring; null for a class.
     * @param  string  $currency  The organization's currency.
     * @return bool|Refusal Whether anything changed; the first refusal met.
     */
    private function changed(Event $event, array $wanted, ?array $categories, string $currency): bool|Refusal
    {
        $published = $event->published_at !== null;
        if ($published && ! $wanted['published']) {
            return new Refusal(RefusalCode::Malformed, 'The source shows it to its admins alone, and a published event is never taken back. Cancel it here if it should not be shown.', 'A published event is never made a draft.');
        }
        $meetings = $this->book->meetingsOf([$event])[$event->id] ?? [];
        $over = $this->book->isOver($meetings);
        $any = false;
        if ($categories !== null) {
            $current = $this->book->factsOf($event);
            $registration = self::registrationOf($wanted['memberPrice']?->amount, $wanted['nonmemberPrice']?->amount);
            [$member, $nonmember] = EventFacts::pricesOf($registration, $event->private, $wanted['audience'], $currency, $wanted['memberPrice'], $wanted['nonmemberPrice'], null);
            $seats = EventFacts::seatsOf($registration, $wanted['seats']);
            // The source has one price of each: the event's first level holds them, and it keeps no other.
            $level = $current->pricingLevels[0] ?? null;
            $same = static fn (?Money $a, ?Money $b): bool => $a?->amount === $b?->amount && $a?->currency === $b?->currency;
            $keys = array_map(static fn (EventCategory $category): int => $category->id, $categories);
            $had = $current->categoryKeys;
            sort($keys);
            sort($had);
            $sent = [];
            if ($current->title !== $wanted['title']) {
                $sent[] = 'title';
            }
            if ($current->description !== $wanted['description']) {
                $sent[] = 'description';
            }
            if ($keys !== $had) {
                $sent[] = 'categoryIds';
            }
            if ($current->whoCanCome?->audience !== $wanted['audience']) {
                $sent[] = 'whoCanCome';
            }
            if ($current->registration !== $registration || $current->seats !== $seats || count($current->pricingLevels) !== 1 || ! $same($level?->memberPrice, $member) || ! $same($level?->nonmemberPrice, $nonmember)) {
                array_push($sent, 'registration', 'seats', 'pricingLevels');
            }
            if ($published && ! $over) {
                $lacks = EventBook::lacksToPublish(true, true, true, $registration, $wanted['audience'], [new PricingLevelInput(null, null, null, $member, $nonmember, null, null)], false);
                if ($lacks !== []) {
                    return EventBook::incomplete($lacks);
                }
            }
            if ($sent !== []) {
                $changed = $this->book->change($event, $this->input($wanted, $categories, $sent, $current->whoCanCome?->ageLines->all() ?? [], $level));
                if ($changed instanceof Refusal) {
                    return $changed;
                }
                $any = true;
            }
        } elseif ($published && ! $over) {
            // A class's prices are its course's and the import changes none, so it is held to the same check as it stands.
            $rules = $this->book->rulesOf($event);
            $lacks = EventBook::lacksToPublish(true, true, true, $event->registration, $rules->whoCanCome->audience, $rules->offered(), true);
            if ($lacks !== []) {
                return EventBook::incomplete($lacks);
            }
        }
        if (! $this->sameSchedule($event, $meetings, $wanted)) {
            usort($meetings, static fn (EventMeeting $a, EventMeeting $b): int => $a->starts_at <=> $b->starts_at);
            $inputs = [];
            foreach ($wanted['meetings'] as $index => $span) {
                $inputs[] = new MeetingInput(($meetings[$index] ?? null)?->public_id, $span[0], $span[1]);
            }
            $moved = $this->book->schedule($event, new EventSchedule($inputs, new EventPlaceInput(EventPlaceType::Elsewhere, words: $wanted['place']), self::MOVE_REASON), true);
            if ($moved instanceof Refusal) {
                return $moved;
            }
            // The source tells its own registrants of a move, and nobody is told of a move of an event that had ended.
            if (! $over) {
                $this->moves->tell($moved, $this->ids->next()->value, $this->registrations->broughtOf($moved));
            }
            $any = true;
        }
        if (! $published && $wanted['published']) {
            $done = $this->book->publish($event);
            if ($done instanceof Refusal) {
                return $done;
            }
            $any = true;
        }

        return $any;
    }

    /**
     * Whether a linked event was changed here since the import last wrote on it: the digest kept on its link
     * differs from the event's as it stands. A link with no digest, or while none can be kept, is read as
     * not changed.
     *
     * @param  ImportLink  $link  The event's link.
     * @param  Event  $event  The event.
     */
    private function changedHere(ImportLink $link, Event $event): bool
    {
        if (! $this->columns->keepsDigest()) {
            return false;
        }

        return $link->written_digest !== null && self::differs($link, $this->digestOf($event));
    }

    /**
     * Whether the digest kept on a link differs from an event's as it stands; a link with none does not.
     *
     * @param  ImportLink  $link  The event's link.
     * @param  string  $digest  The event's digest as it stands.
     */
    private static function differs(ImportLink $link, string $digest): bool
    {
        return $link->written_digest !== null && ! hash_equals($link->written_digest, $digest);
    }

    /**
     * Keep on an event's link the digest of the event as the import has just written it, in the open
     * transaction, where it differs from the one kept; nothing while none can be kept.
     *
     * @param  ImportLink  $link  The event's link.
     * @param  Event  $event  The event.
     */
    private function keepDigest(ImportLink $link, Event $event): void
    {
        if (! $this->columns->keepsDigest()) {
            return;
        }
        $digest = $this->digestOf($event->refresh());
        if ($link->written_digest !== $digest) {
            $link->written_digest = $digest;
            $link->save();
        }
    }

    /**
     * The digest of what the import writes on an event, as it stands here ({@see digestsOf()}).
     *
     * @param  Event  $event  The event.
     */
    private function digestOf(Event $event): string
    {
        return $this->digestsOf([$event])[$event->id];
    }

    /**
     * The digest of what the import writes on each of some events, as each stands here, with the same few
     * statements however many there are: a SHA-256 of a fixed, ordered encoding of, for a general event
     * alone, its title, description, audience, how a person comes, its two prices, its seat limit and its
     * categories' public ids sorted, since a class holds none of them; and for every event whether it is
     * published, whether it is canceled, the words of its place, its meetings' starts and ends, and the row
     * keys of who teaches it sorted ({@see EventInstructor}), never the people's ids: a merge moves those rows
     * to the person kept in place, so a merge alone changes nothing, while an instructor removed or added
     * here still does. The import's own naming keeps the rows of those it names again
     * ({@see EventInstructors::set()}), and the digest is taken after its write, from the rows as they stand.
     * The one case a merge is read as a change here is where both people merged taught the same event, so
     * one row goes: the event is then left as changed here, the safe side.
     *
     * @param  list<Event>  $events  The events.
     * @return array<int, string> By the events' row keys.
     */
    private function digestsOf(array $events): array
    {
        if ($events === []) {
            return [];
        }
        $moment = static fn (\DateTimeInterface $at): string => \DateTimeImmutable::createFromInterface($at)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u');
        $money = static fn (?Money $money): ?array => $money === null ? null : [$money->amount, $money->currency];
        $meetings = $this->book->meetingsOf($events);
        $instructors = [];
        foreach (EventInstructor::query()->whereIn('event_id', array_map(static fn (Event $event): int => $event->id, $events))->get(['id', 'event_id']) as $row) {
            $instructors[$row->event_id][] = $row->id;
        }
        $own = array_values(array_filter($events, static fn (Event $event): bool => $event->course_id === null));
        $general = array_map(static fn (Event $event): int => $event->id, $own);
        $rules = $this->rules->of($own);
        $categories = [];
        if ($general !== []) {
            $rows = $this->connections->connection()->table('event_category_links')->join('event_categories', 'event_categories.id', '=', 'event_category_links.event_category_id')
                ->whereIn('event_category_links.event_id', $general)->get(['event_category_links.event_id', 'event_categories.public_id']);
            foreach ($rows as $row) {
                $categories[(int) $row->event_id][] = (string) $row->public_id;
            }
        }
        $digests = [];
        foreach ($events as $event) {
            $spans = array_map(static fn (EventMeeting $meeting): array => [$moment($meeting->starts_at), $moment($meeting->ends_at)], $meetings[$event->id] ?? []);
            sort($spans);
            $taught = $instructors[$event->id] ?? [];
            sort($taught);
            $parts = [];
            if ($event->course_id === null) {
                $named = $categories[$event->id] ?? [];
                sort($named);
                $parts = [
                    $event->title,
                    $event->description,
                    ($event->audience ?? EventAudience::Everyone)->value,
                    $event->registration->value,
                    $money($rules[$event->id]->first()->memberPrice),
                    $money($rules[$event->id]->first()->nonmemberPrice),
                    $rules[$event->id]->seats,
                    $named,
                ];
            }
            $parts = [...$parts, $event->published_at !== null, $event->canceled_at !== null, $event->place_words, $spans, $taught];
            $digests[$event->id] = hash('sha256', json_encode($parts, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        return $digests;
    }

    /**
     * Whether a linked event's place and meetings are what was read.
     *
     * @param  Event  $event  The event.
     * @param  list<EventMeeting>  $meetings  Its meetings.
     * @param  array{place: string, meetings: list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>}  $wanted  What was read.
     */
    private function sameSchedule(Event $event, array $meetings, array $wanted): bool
    {
        if ($event->place_type !== EventPlaceType::Elsewhere || $event->place_words !== $wanted['place'] || count($meetings) !== count($wanted['meetings'])) {
            return false;
        }
        usort($meetings, static fn (EventMeeting $a, EventMeeting $b): int => $a->starts_at <=> $b->starts_at);
        foreach ($wanted['meetings'] as $index => [$start, $end]) {
            if ($meetings[$index]->starts_at->getTimestamp() !== $start->getTimestamp() || $meetings[$index]->ends_at->getTimestamp() !== $end->getTimestamp()) {
                return false;
            }
        }

        return true;
    }

    /**
     * The facts sent to the events part.
     *
     * @param  array{title: ?string, description: string, audience: EventAudience, memberPrice: ?Money, nonmemberPrice: ?Money, seats: ?int}  $wanted  What was read.
     * @param  list<EventCategory>  $categories  The categories its tags bring.
     * @param  list<string>  $sent  The facts sent, each one of {@see EventInput::FIELDS}.
     * @param  array<int, AgeLine>  $ageLines  The age lines sent with who can come, keyed by the age each band starts at: the event's own as they stand, since a run changes only what the source gives, and none for an event made.
     * @param  ?PricingLevelInput  $level  The event's first pricing level as it stands, which keeps the prices read, for a change; null for an event made, which is given one.
     */
    private function input(array $wanted, array $categories, array $sent, array $ageLines = [], ?PricingLevelInput $level = null): EventInput
    {
        return new EventInput(
            $sent,
            title: $wanted['title'],
            description: $wanted['description'],
            categoryIds: array_map(static fn (EventCategory $category): string => $category->public_id, $categories),
            audience: $wanted['audience'],
            registration: self::registrationOf($wanted['memberPrice']?->amount, $wanted['nonmemberPrice']?->amount),
            seats: $wanted['seats'],
            pricingLevels: [new PricingLevelInput($level?->id, $level?->name, $level?->description, $wanted['memberPrice'], $wanted['nonmemberPrice'], $level?->materialsFee, $level?->limit)],
            ageLines: array_map(static fn (int $fromAge, AgeLine $line): array => ['fromAge' => $fromAge, 'line' => $line], array_keys($ageLines), array_values($ageLines)),
        );
    }

    /**
     * The categories a general event is in: those its tags bring ({@see ImportedEventCategories}), or, for
     * an event with no tag, the category the setting names for the source, where it names one; with the
     * notes of the tags that bring none.
     *
     * @param  list<string>  $tags  The tags, trimmed.
     * @param  ?EventCategory  $untagged  The category an event with no tag is given; null for none.
     * @return array{0: list<EventCategory>, 1: list<string>}
     */
    private function categoriesFor(array $tags, ?EventCategory $untagged): array
    {
        if ($tags === []) {
            return [$untagged === null ? [] : [$untagged], []];
        }

        return $this->categories->of($tags);
    }

    /**
     * The tags that mark a general event of a source, as the setting has them, by the tag as it is compared.
     *
     * @param  string  $sourceName  The source's name.
     * @return array<string, string>
     */
    private function generalTags(string $sourceName): array
    {
        $listed = $this->settings->structured(ImportSettings::GENERAL_EVENT_TAGS)[$sourceName] ?? [];
        $tags = [];
        foreach (is_array($listed) ? $listed : [] as $tag) {
            if (is_string($tag) && ImportSettings::tagCompared($tag) !== '') {
                $tags[ImportSettings::tagCompared($tag)] ??= trim($tag);
            }
        }

        return $tags;
    }

    /**
     * Of an event's tags, those that mark a general event, as the setting has them, each once.
     *
     * @param  list<string>  $tags  The event's tags.
     * @param  array<string, string>  $general  The tags that mark a general event, by the tag as it is compared.
     * @return list<string>
     */
    private static function generalTagsOf(array $tags, array $general): array
    {
        $carried = [];
        foreach ($tags as $tag) {
            $compared = ImportSettings::tagCompared($tag);
            if (isset($general[$compared])) {
                $carried[$compared] = $general[$compared];
            }
        }

        return array_values($carried);
    }

    /**
     * The category in use the setting names for a source's events with no tag; null where it names none,
     * or one no longer in use.
     *
     * @param  string  $sourceName  The source's name.
     */
    private function untaggedCategory(string $sourceName): ?EventCategory
    {
        $id = $this->settings->structured(ImportSettings::UNTAGGED_EVENT_CATEGORY)[$sourceName] ?? null;

        return is_string($id) ? EventCategory::query()->where('public_id', $id)->whereNull('retired_at')->first() : null;
    }

    /**
     * What a record of an event in full says it is, held to the operation's own limits; the words of why it
     * cannot be placed otherwise.
     *
     * @param  ImportedRecord  $record  The event in full.
     * @param  string  $currency  The organization's currency.
     * @return Wanted|string
     */
    private function wanted(ImportedRecord $record, string $currency): array|string
    {
        $fields = $record->fields;
        $end = ImportFields::moment($fields, ImportFields::ENDS_AT);
        if (! $end instanceof \DateTimeImmutable) {
            return $end === false ? 'Its end is not a moment with an offset.' : 'It gives no end.';
        }
        $place = ImportFields::text($fields, ImportFields::PLACE);
        if ($place === null) {
            return 'It gives no place.';
        }
        $audience = match (ImportFields::text($fields, ImportFields::AUDIENCE) ?? ImportFields::AUDIENCE_EVERYONE) {
            ImportFields::AUDIENCE_EVERYONE => EventAudience::Everyone,
            ImportFields::AUDIENCE_MEMBERS, ImportFields::AUDIENCE_ADMINS => EventAudience::Members,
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
        $meetings = [];
        for ($index = 0; array_key_exists(ImportFields::meetingField($index, ImportFields::STARTS_AT), $fields); $index++) {
            $start = ImportFields::moment($fields, ImportFields::meetingField($index, ImportFields::STARTS_AT));
            $finish = ImportFields::moment($fields, ImportFields::meetingField($index, ImportFields::ENDS_AT));
            if (! $start instanceof \DateTimeImmutable || ! $finish instanceof \DateTimeImmutable) {
                return 'A meeting\'s start or end is not a moment with an offset.';
            }
            $meetings[] = [$start, $finish];
        }
        if ($meetings === []) {
            return 'It gives no meeting.';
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
        $refused = $this->beyondLimits($title, $description, $place, $prices, $seats, $meetings);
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
            'meetings' => $meetings,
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
     * @param  list<array{0: \DateTimeImmutable, 1: \DateTimeImmutable}>  $meetings  The meetings.
     */
    private function beyondLimits(?string $title, string $description, string $place, array $prices, ?int $seats, array $meetings): ?string
    {
        $body = [
            'description' => $description,
            'place' => ['type' => EventPlaceType::Elsewhere->value, 'words' => $place],
            'meetings' => array_map(static fn (array $span): array => ['startsAt' => $span[0]->format(\DateTimeInterface::ATOM), 'endsAt' => $span[1]->format(\DateTimeInterface::ATOM)], $meetings),
        ];
        if ($title !== null) {
            $body['title'] = $title;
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
        $validator = $this->validation->make($body, [...EventFields::factRules(), ...EventFields::placeRules(true), ...EventFields::meetingRules(false)]);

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
     * End the open requests for a class's course and tell each person, as the listener on a class published
     * here does ({@see ClassRequests::scheduled()}). It runs as the system and not as the import, whose
     * writes announce nothing, since a request is made here and is no record the run brings: each request's
     * end announces its own hook (MIG-22). The audit trail still names the run as its cause.
     *
     * @param  Event  $event  The class the run published.
     */
    private function tellRequests(Event $event): void
    {
        $run = $this->actors->current();
        $this->actors->actingAs(new Actor(
            origin: ActorOrigin::Job,
            type: ActorType::System,
            credentialType: CredentialType::None,
            requestId: $run?->requestId,
            forPersonId: $run?->forPersonId,
            cause: $run->cause ?? 'importRun',
        ), fn (): int => $this->requests->scheduled($event));
    }
}
