<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Enums\WorkingTable;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Models\Registrations\EventCheckIn;
use App\Models\Registrations\Registration;
use App\Services\Events\EventRepository;
use App\Services\Events\EventRules;
use App\Services\Registrations\AttendanceDueAnnouncements;
use App\Services\Registrations\Registrations;
use App\Support\Events\GuestRule;
use App\Support\Events\SeatsTaken;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportTally;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;

/**
 * Brings the registrations a source holds for its events (docs/design.md MIG-2, MIG-3, MIG-6, MIG-22,
 * MIG-23, EVT-6): each registration of an event read in full is a real registration here, brought through
 * the registrations part's one way in for an import ({@see Registrations::bring()}): it takes a seat, and one
 * for each guest, shows on the roster and on its person's page, and is given at no charge with its reason,
 * since it is paid or owed in the old member system. Nothing of it is charged, announced or told, and no
 * check-in, no mark of completion and no certification is written: the source's check-in names no meeting
 * and was made under none of this system's rules, so the source's count of people checked in is compared
 * and nothing more.
 *
 * Each is placed after its event, in the event's transaction, under its lock. Its person is the source's
 * person, found by their link: every contact comes as a person here (MIG-2), a guest or a nonmember who
 * registered there among them, and one whose person is not placed is listed not placed, and is brought by a
 * later run once they are, as a payer waits. A guest the source does not name is a guest of its
 * registration, and is no person of their own. One not linked yet and not canceled at the source is brought
 * and linked; one linked and canceled at the source, and live here, is canceled
 * ({@see Registrations::cancelBrought()}); one linked and canceled here is left, since this system is in
 * charge of a registration canceled here, and is counted refused, with the cause its cancel names; one linked and live in both has its guests
 * brought up to date where they differ, and nothing else; one linked that the event's list no longer gives is
 * listed as gone and left (R117). A registration is brought to an event changed here too, since it is a
 * record of its own, and none is brought to an event canceled here, which is listed. A person who holds a
 * registration here for the event already holds one seat: the one here stands, and the source's is linked
 * to nothing and listed.
 *
 * Where the source holds more registrations than the seats left here, every one is still brought, since each
 * person holds a seat there and paid or owes there: the event then stands full, its seats left never below
 * none, nobody's seat is taken, and the run lists the event with how many it is over.
 *
 * An event whose last meeting had ended before the run that first brought it, the moment of its link, never
 * waits for attendance (MIG-23): it is passed over in the transaction that places its registrations, and a
 * whole run passes over every such linked event that has no claim yet. An event brought while still to come
 * is live here, and its attendance comes due as any event's, taken here by a person.
 *
 * While a link cannot name a registration, none is brought and the comparison's lines count none here.
 */
final readonly class ImportedRegistrations
{
    /** The type a run's lines name a registration by. */
    public const string LINE_TYPE = 'registrations';

    /** The type a run's lines name an event by. */
    private const string EVENT_LINE_TYPE = 'events';

    /** What the run lists of a registration at the source whose person registered here as well. */
    public const string REGISTERED_HERE_TOO = 'They registered here as well, so the seat here stands.';

    /** What the run lists of a registration at the source whose person holds another the import brought. */
    public const string BROUGHT_TWICE = 'Its person holds another registration the import brought for this event, so it is linked to nothing.';

    /** What the run lists of a linked registration canceled here that the source still gives. */
    public const string CANCELED_HERE = 'It was canceled here, so the import leaves it.';

    /**
     * What the run lists of a linked registration canceled because the source canceled it, that the source
     * gives live again: it stays canceled, and every later run lists it so until an admin registers the person.
     */
    public const string CANCELED_AT_SOURCE = 'It was canceled here because the source canceled it, and the source now gives it again. The import leaves it canceled; register the person here if they should have the seat.';

    /** What the run lists of an event canceled here whose source gives registrations not brought. */
    public const string EVENT_CANCELED_HERE = 'It was canceled here, so no registration is brought to it.';

    /** What the run lists of a linked registration the event's list no longer gives. */
    public const string GONE = 'The source no longer gives it; the import ends nothing here for it, so it waits for an admin to settle.';

    /** The comparison's line of the registrations of the events read. */
    public const string COMPARED = 'registrations';

    /** The comparison's line of the registrations made here for those events. */
    public const string MADE_HERE = 'registrations made here';

    /** The comparison's line of the registrations not canceled checked in at those events. */
    public const string CHECKED_IN = 'registrations checked in';

    /** How many ids a statement names at most. */
    private const int CHUNK = 1000;

    /**
     * @param  ConnectionResolverInterface  $connections  The reads, and the transaction a whole run's passing over runs in. Its default connection is asked at each call.
     * @param  ImportLinks  $links  The link of each registration brought, and of each person.
     * @param  ImportLinkColumns  $columns  Whether a link can name a registration.
     * @param  Registrations  $registrations  Brings a registration, and cancels one brought.
     * @param  AttendanceDueAnnouncements  $attendance  Passes over an event that had ended before it was brought.
     * @param  EventRepository  $repository  Each event's meetings.
     * @param  EventRules  $rules  Each event's seats, a class's its course's.
     * @param  SeatsTaken  $taken  The seats taken of each event.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ImportLinks $links,
        private ImportLinkColumns $columns,
        private Registrations $registrations,
        private AttendanceDueAnnouncements $attendance,
        private EventRepository $repository,
        private EventRules $rules,
        private SeatsTaken $taken,
    ) {}

    /**
     * Whether a link can name a registration, and so whether a run brings them.
     */
    public function ready(): bool
    {
        return $this->columns->linksRegistrations();
    }

    /**
     * Place the registrations of one event read in full, inside the event's open transaction, its row
     * locked or made in it.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  Event  $event  The event, linked.
     * @param  ImportLink  $eventLink  The event's link, whose moment says when the import first brought it.
     * @param  ImportedRecord  $record  The event in full.
     * @param  ImportTally  $tally  What the run has done.
     */
    public function place(int $pluginId, Event $event, ImportLink $eventLink, ImportedRecord $record, ImportTally $tally): void
    {
        if (! $this->ready()) {
            return;
        }
        $event = Event::query()->whereKey($event->id)->firstOrFail();
        $read = $this->readOf($record, $tally);
        $links = $this->links->linksAmong($pluginId, ImportLinkType::Registration, array_map(strval(...), array_keys($read)));
        if ($event->canceled_at !== null) {
            // Nothing is brought to it and nothing linked is touched: one the source gives live that is not
            // linked yet is refused, the event listed once, and every other is unchanged.
            $listed = false;
            foreach ($read as $externalId => $one) {
                if (isset($links[(string) $externalId]) || $one['canceled']) {
                    $tally->count(ImportOutcome::Unchanged);

                    continue;
                }
                $tally->count(ImportOutcome::Refused);
                if (! $listed) {
                    $tally->difference(self::EVENT_LINE_TYPE, $record->externalId, self::EVENT_CANCELED_HERE);
                    $listed = true;
                }
            }

            return;
        }
        /** @var array<int, Registration> $linked */
        $linked = Registration::query()->whereKey(array_values(array_map(static fn (ImportLink $link): int => $link->localId(), $links)))->get()->keyBy('id')->all();
        foreach ($read as $externalId => $one) {
            $reference = (string) $externalId;
            $link = $links[$reference] ?? null;
            if ($link !== null) {
                $this->bringUpToDate($event, $linked[$link->localId()] ?? null, $reference, $one, $record->externalId, $tally);
            } elseif (! $one['canceled']) {
                $this->bringOne($pluginId, $event, $reference, $one, $record->externalId, $tally);
            } else {
                // Canceled at the source before it was ever brought: there is nothing to bring.
                $tally->count(ImportOutcome::Unchanged);
            }
        }
        $this->listGone($pluginId, $event, array_map(strval(...), array_keys($read)), $tally);
        $this->passOverEndedBefore($event, $eventLink);
        $this->listOver($event, $record->externalId, $tally);
    }

    /**
     * Pass over every event of a source that the import first brought after its last meeting had ended and
     * that has no claim yet, so none waits for attendance nobody here took (MIG-23), in one transaction. Run
     * once at the end of each whole run.
     *
     * @param  int  $pluginId  The source's plugin record.
     */
    public function passOverEveryEndedBefore(int $pluginId): void
    {
        $events = Event::query()
            ->select('events.*')
            ->join('import_links', 'import_links.event_id', '=', 'events.id')
            ->where('import_links.plugin_id', $pluginId)
            ->where('import_links.type', ImportLinkType::Event->value)
            ->whereRaw('(SELECT max(event_meetings.ends_at) FROM event_meetings WHERE event_meetings.event_id = events.id) <= import_links.created_at')
            ->whereNotExists(static function (Builder $claims): void {
                $claims->selectRaw('1')->from(WorkingTable::AttendanceDueAnnouncements->value)->whereColumn('attendance_due_announcements.event_id', 'events.id');
            })
            ->orderBy('events.id')
            ->get()->all();
        if ($events === []) {
            return;
        }
        $this->connections->connection()->transaction(function () use ($events): void {
            foreach ($events as $event) {
                $this->attendance->passOver($event);
            }
        });
    }

    /**
     * The row keys of an event's live registrations that an import brought, as their links name them, in
     * one statement: those a run's notice of a move leaves out. None while a link cannot name a
     * registration.
     *
     * @param  Event  $event  The event.
     * @return list<int>
     */
    public function broughtOf(Event $event): array
    {
        if (! $this->ready()) {
            return [];
        }

        return array_values(array_map(intval(...), Registration::query()->where('event_id', $event->id)->whereNull('canceled_at')
            ->whereExists(fn (Builder $links): Builder => $this->registrationLinks($links))->pluck('id')->all()));
    }

    /**
     * What the comparison counts here of the registrations of the source's events a run read: the live
     * registrations of those events that a link of the source names, the live ones no link names, made here,
     * and the registrations not canceled checked in at them, each counted once however many meetings it was
     * checked in at, and its guests not counted. Every figure is none while a link cannot name a
     * registration.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<string>  $eventIds  The source's ids of the events read.
     * @return array{linked: int, madeHere: int, checkedIn: int}
     */
    public function figures(int $pluginId, array $eventIds): array
    {
        $figures = ['linked' => 0, 'madeHere' => 0, 'checkedIn' => 0];
        if (! $this->ready()) {
            return $figures;
        }
        $eventKeys = array_values(array_filter(array_map(static fn (ImportLink $link): ?int => $link->event_id, $this->links->linksAmong($pluginId, ImportLinkType::Event, $eventIds)), static fn (?int $key): bool => $key !== null));
        foreach (array_chunk($eventKeys, self::CHUNK) as $chunk) {
            $figures['linked'] += Registration::query()->whereIn('event_id', $chunk)->whereNull('canceled_at')
                ->whereExists(fn (Builder $links): Builder => $this->registrationLinks($links)->where('import_links.plugin_id', $pluginId))->count();
            $figures['madeHere'] += Registration::query()->whereIn('event_id', $chunk)->whereNull('canceled_at')
                ->whereNotExists(fn (Builder $links): Builder => $this->registrationLinks($links))->count();
            $figures['checkedIn'] += EventCheckIn::query()->whereNotNull('checked_in_at')
                ->whereIn('event_registration_id', static fn (Builder $registrations): Builder => $registrations->select('id')->from('event_registrations')->whereIn('event_id', $chunk)->whereNull('canceled_at'))
                ->distinct()->count('event_registration_id');
        }

        return $figures;
    }

    /**
     * The live links of registrations that name the registration a query is over.
     *
     * @param  Builder  $links  The query of the links.
     */
    private function registrationLinks(Builder $links): Builder
    {
        $links->selectRaw('1')->from('import_links')->whereColumn('import_links.event_registration_id', 'event_registrations.id')->where('import_links.type', ImportLinkType::Registration->value);

        return $this->columns->live($links);
    }

    /**
     * The registrations an event in full gives, by the source's id for each, the first of each id kept, with
     * each one that cannot be read listed not placed.
     *
     * @param  ImportedRecord  $record  The event in full.
     * @param  ImportTally  $tally  What the run has done.
     * @return array<string, array{person: ?string, guests: int, canceled: bool}>
     */
    private function readOf(ImportedRecord $record, ImportTally $tally): array
    {
        $fields = $record->fields;
        $read = [];
        for ($index = 0; array_key_exists(ImportFields::registrationField($index, ImportFields::REGISTRATION_ID), $fields); $index++) {
            $externalId = ImportFields::text($fields, ImportFields::registrationField($index, ImportFields::REGISTRATION_ID));
            if ($externalId === null) {
                $tally->unplaced(self::LINE_TYPE, $record->externalId, "A registration of the event {$record->externalId} gives no id.");

                continue;
            }
            if (isset($read[$externalId])) {
                continue;
            }
            $guests = ImportFields::amount($fields, ImportFields::registrationField($index, ImportFields::REGISTRATION_GUESTS));
            $canceled = $fields[ImportFields::registrationField($index, ImportFields::REGISTRATION_CANCELED)] ?? false;
            if ($guests === false || ($guests !== null && $guests < 0)) {
                $tally->unplaced(self::LINE_TYPE, $externalId, "Its guests are not a whole number, 0 or more. It is a registration for the event {$record->externalId}.");

                continue;
            }
            if (! is_bool($canceled)) {
                $tally->unplaced(self::LINE_TYPE, $externalId, "Whether it was canceled is not a yes or no. It is a registration for the event {$record->externalId}.");

                continue;
            }
            $read[$externalId] = [
                'person' => ImportFields::text($fields, ImportFields::registrationField($index, ImportFields::REGISTRATION_PERSON)),
                'guests' => $guests ?? 0,
                'canceled' => $canceled,
            ];
        }

        return $read;
    }

    /**
     * Bring one registration not linked yet, and link it; list it where its person is not placed, or holds a
     * registration for the event already.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  Event  $event  The event.
     * @param  string  $externalId  The source's id for the registration.
     * @param  array{person: ?string, guests: int, canceled: bool}  $one  What was read of it.
     * @param  string  $eventId  The source's id for the event.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function bringOne(int $pluginId, Event $event, string $externalId, array $one, string $eventId, ImportTally $tally): void
    {
        $personLink = $one['person'] === null ? null : $this->links->find($pluginId, ImportLinkType::Person, $one['person']);
        $person = $personLink === null ? null : Person::query()->whereKey($personLink->localId())->first();
        if ($person === null) {
            $tally->unplaced(self::LINE_TYPE, $externalId, ($one['person'] === null ? 'It names no person.' : 'The person registered is not placed.')." It is a registration for the event {$eventId}.");

            return;
        }
        $brought = $this->registrations->bring($event, $person, $one['guests']);
        if ($brought instanceof Refusal) {
            if ($brought->code !== RefusalCode::AlreadyRegistered) {
                throw new \LogicException('A registration is brought or refused as already registered.');
            }
            $tally->difference(self::LINE_TYPE, $externalId, ($this->heldByBrought($event, $person) ? self::BROUGHT_TWICE : self::REGISTERED_HERE_TOO)." It is a registration for the event {$eventId}.", $person->id);
            $tally->count(ImportOutcome::Refused);

            return;
        }
        $this->links->link($pluginId, ImportLinkType::Registration, $externalId, $brought->id);
        $tally->count(ImportOutcome::Made);
        if ($one['guests'] > GuestRule::MOST) {
            $tally->difference(self::LINE_TYPE, $externalId, 'It brings more than '.GuestRule::MOST.' guests, so it brings '.GuestRule::MOST.' here.', $person->id);
        }
    }

    /**
     * Whether the live registration a person holds for an event is one the import brought.
     *
     * @param  Event  $event  The event.
     * @param  Person  $person  The person.
     */
    private function heldByBrought(Event $event, Person $person): bool
    {
        return Registration::query()->where('event_id', $event->id)->where('person_id', $person->id)->whereNull('canceled_at')
            ->whereExists(fn (Builder $links): Builder => $this->registrationLinks($links))->exists();
    }

    /**
     * Bring a linked registration up to date: cancel it where the source canceled it and it is live here,
     * leave it and count it refused where it was canceled here and the source still gives it live, and
     * otherwise bring its guests up to date where they differ.
     *
     * @param  Event  $event  The event.
     * @param  ?Registration  $registration  The registration it is linked to.
     * @param  string  $externalId  The source's id for it.
     * @param  array{person: ?string, guests: int, canceled: bool}  $one  What was read of it.
     * @param  string  $eventId  The source's id for the event.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function bringUpToDate(Event $event, ?Registration $registration, string $externalId, array $one, string $eventId, ImportTally $tally): void
    {
        if ($registration === null || $registration->event_id !== $event->id) {
            $tally->count(ImportOutcome::Unchanged);
            $tally->difference(self::LINE_TYPE, $externalId, "It is linked to a registration of another event here, so the import leaves it. The source gives it for the event {$eventId}.");

            return;
        }
        if ($registration->canceled_at !== null) {
            if ($one['canceled']) {
                $tally->count(ImportOutcome::Unchanged);
            } else {
                $tally->refused(self::LINE_TYPE, $externalId, $registration->cancel_reason === Registrations::BROUGHT_CANCEL_REASON ? self::CANCELED_AT_SOURCE : self::CANCELED_HERE);
            }

            return;
        }
        if ($one['canceled']) {
            $this->registrations->cancelBrought($registration);
            $tally->count(ImportOutcome::Changed);

            return;
        }
        $guests = max(0, min(GuestRule::MOST, $one['guests']));
        if ($registration->guest_count === $guests) {
            $tally->count(ImportOutcome::Unchanged);

            return;
        }
        $locked = Registration::query()->whereKey($registration->id)->lockForUpdate()->firstOrFail();
        $locked->guest_count = $guests;
        $locked->save();
        $tally->count(ImportOutcome::Changed);
    }

    /**
     * List each registration of an event, linked from the source, that the event's list no longer gives,
     * by its person, and leave it (R117).
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  Event  $event  The event.
     * @param  list<string>  $given  The source's ids of the registrations the event's list gives.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function listGone(int $pluginId, Event $event, array $given, ImportTally $tally): void
    {
        $query = $this->columns->live(ImportLink::query())
            ->where('plugin_id', $pluginId)->where('type', ImportLinkType::Registration->value)
            ->whereIn('event_registration_id', static fn (Builder $registrations): Builder => $registrations->select('id')->from('event_registrations')->where('event_id', $event->id));
        if ($given !== []) {
            $query->whereNotIn('source_reference', $given);
        }
        $gone = $query->orderBy('id')->get()->all();
        if ($gone === []) {
            return;
        }
        $people = Registration::query()->whereKey(array_map(static fn (ImportLink $link): int => $link->localId(), $gone))->pluck('person_id', 'id')->all();
        foreach ($gone as $link) {
            $person = $people[$link->localId()] ?? null;
            $tally->gone(self::LINE_TYPE, $link->source_reference, self::GONE, is_int($person) ? $person : null);
        }
    }

    /**
     * Pass over an event the import first brought after its last meeting had ended, in the open
     * transaction, so its attendance is never due.
     *
     * @param  Event  $event  The event.
     * @param  ImportLink  $eventLink  The event's link.
     */
    private function passOverEndedBefore(Event $event, ImportLink $eventLink): void
    {
        $ends = array_map(static fn (EventMeeting $meeting): int => $meeting->ends_at->getTimestamp(), $this->repository->meetingsOf([$event])[$event->id] ?? []);
        if ($ends !== [] && max($ends) <= $eventLink->created_at->getTimestamp()) {
            $this->attendance->passOver($event);
        }
    }

    /**
     * List an event whose seats taken are more than it has, with how many it is over.
     *
     * @param  Event  $event  The event.
     * @param  string  $eventId  The source's id for it.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function listOver(Event $event, string $eventId, ImportTally $tally): void
    {
        $limit = $this->rules->of([$event])[$event->id]->seats;
        $taken = $this->taken->of([$event->id])[$event->id] ?? 0;
        if ($limit !== null && $taken > $limit) {
            $over = $taken - $limit;
            $tally->difference(self::EVENT_LINE_TYPE, $eventId, "Its registrations take {$taken} seats of its {$limit}, {$over} more than it has. Every registration at the source is brought, so it stands full here.");
        }
    }
}
