<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportLinkEnd;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\PluginReferenceType;
use App\Enums\WorkingTable;
use App\Models\Imports\ImportLink;
use App\Models\People\Person;
use App\Models\Registrations\CheckIn;
use App\Models\Registrations\Registration;
use App\Models\Sessions\Session;
use App\Services\Registrations\AttendanceDueAnnouncements;
use App\Services\Registrations\Registrations;
use App\Services\Sessions\SessionRules;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportTally;
use App\Support\Imports\LineDetails;
use App\Support\Refusal;
use App\Support\Sessions\GuestRule;
use App\Support\Sessions\SeatsTaken;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Query\Builder;

/**
 * Brings the registrations a source holds for its sessions as real registrations here, through the
 * registrations part's one way in for an import, {@see Registrations::bring()} (MIG-2, MIG-3, MIG-6,
 * MIG-22, MIG-23, EVT-6).
 *
 * Each registration of a session read in full takes a seat, and one for each guest, shows on the roster and
 * on its person's page, and is given at no charge with its reason, since it is paid or owed in the old member
 * system; nothing of it is charged, announced or told, and no check-in, mark of completion or certification
 * is written, since the source's check-in was made under none of this system's rules and its count of
 * people checked in is compared and nothing more. Each is placed after its session, in the session's
 * transaction, under its lock, for the source's person found by their link, a guest or a nonmember among
 * them, a guest the source does not name being a guest of its registration and no person of their own: one
 * whose person is not placed is listed and brought by a later run once they are, one not linked and not
 * canceled at the source is brought and linked, one linked and canceled at the source and live here is
 * canceled ({@see Registrations::cancelBrought()}), one canceled here is left and counted refused with the
 * cause its cancel names, since this system is in charge of it, one live in both has its guests brought up
 * to date and nothing else, one the session's list has stopped giving is canceled as one canceled at the
 * source is, its link ended as gone, unless its person was checked in here, which is listed and left, or the
 * session is over, which keeps it as history with its link ended, and a person who already holds a registration here for the session keeps that one seat, the source's linked to
 * nothing and listed. A session changed here still takes its registrations, each a record of its own, and a
 * session canceled here takes none, listed. More registrations than the seats left are all brought, since
 * each person holds a seat there and paid or owes there: the session stands full, its seats left never below
 * none, nobody's seat is taken, and the run lists the session with how many it is over. A session that had
 * ended before the run that first brought it, the moment of its link, never waits for attendance (MIG-23):
 * it is passed over in the transaction that places its registrations, and a whole run passes over every such
 * linked session that has no claim yet, while a session brought still to come is live here and its
 * attendance comes due as any session's. While a link cannot name a registration, none is brought and the
 * comparison's lines count none here.
 */
final readonly class ImportedRegistrations
{
    /** The type a run's lines name a registration by. */
    public const string LINE_TYPE = 'registrations';

    /** The type a run's lines name a session by. */
    private const string EVENT_LINE_TYPE = 'events';

    /** What the run lists of a registration at the source whose person registered here as well. */
    public const string REGISTERED_HERE_TOO = 'The person of this registration registered here as well, so the seat here stands.';

    /** What the run lists of a registration at the source whose person holds another the import brought. */
    public const string BROUGHT_TWICE = 'The person of this registration holds another registration the import brought for this event, so it is linked to nothing.';

    /** What the run lists of a linked registration canceled here that the source still gives. */
    public const string CANCELED_HERE = 'This registration was canceled here, so the import leaves it.';

    /**
     * What the run lists of a linked registration canceled because the source canceled it, that the source
     * gives live again: it stays canceled, and every later run lists it so until an admin registers the person.
     */
    public const string CANCELED_AT_SOURCE = 'This registration was canceled here because the source canceled it, and the source now gives it again. The import leaves it canceled.';

    /** What the run lists of a session canceled here whose source gives registrations not brought. */
    public const string EVENT_CANCELED_HERE = 'This event was canceled here, so no registration is brought to it.';

    /** What the run lists of a linked registration the session's list has stopped giving, which it canceled. */
    public const string GONE = 'The source no longer gives this registration, so it was canceled here.';

    /** What the run lists of a linked registration the session's list has stopped giving whose person was checked in here. */
    public const string GONE_CHECKED_IN = 'The source no longer gives this registration, but the person was checked in here, so the import leaves it.';

    /** What the run lists of a linked registration the source canceled whose person was checked in here. */
    public const string CANCELED_CHECKED_IN = 'The source canceled this registration, but the person was checked in here, so the import leaves it.';

    /** The comparison's line of the registrations of the sessions read. */
    public const string COMPARED = 'registrations';

    /** The comparison's line of the registrations made here for those sessions. */
    public const string MADE_HERE = 'registrations made here';

    /** The comparison's line of the registrations not canceled checked in at those sessions. */
    public const string CHECKED_IN = 'registrations checked in';

    /** The step of a line that is information alone. */
    private const string NOTHING_TO_DO = SessionImport::NOTHING_TO_DO;

    /** The step of a line whose person is not placed. */
    private const string LINK_THE_PERSON_FIRST = "Link the person's record here first";

    /** How many ids a statement names at most. */
    private const int CHUNK = 1000;

    /**
     * @param  ConnectionResolverInterface  $connections  The reads, and the transaction a whole run's passing over runs in. Its default connection is asked at each call.
     * @param  ImportLinks  $links  The link of each registration brought, and of each person.
     * @param  ImportLinkColumns  $columns  Whether a link can name a registration.
     * @param  Registrations  $registrations  Brings a registration, and cancels one brought.
     * @param  AttendanceDueAnnouncements  $attendance  Passes over a session that had ended before it was brought.
     * @param  SessionRules  $rules  Each session's seats, a class's its program's.
     * @param  SeatsTaken  $taken  The seats taken of each session.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private ImportLinks $links,
        private ImportLinkColumns $columns,
        private Registrations $registrations,
        private AttendanceDueAnnouncements $attendance,
        private SessionRules $rules,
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
     * Place the registrations of one session read in full, inside the session's open transaction, its row
     * locked or made in it.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name, which a step done there names.
     * @param  Session  $session  The session, linked.
     * @param  ImportLink  $sessionLink  The session's link, whose moment says when the import first brought it.
     * @param  ImportedRecord  $record  The session in full.
     * @param  ImportTally  $tally  What the run has done.
     * @param  bool  $over  Whether the session is over, so what its list stopped giving is kept as history.
     */
    public function place(int $pluginId, string $sourceName, Session $session, ImportLink $sessionLink, ImportedRecord $record, ImportTally $tally, bool $over = false): void
    {
        if (! $this->ready()) {
            return;
        }
        $session = Session::query()->whereKey($session->id)->firstOrFail();
        $title = ($this->rules->of([$session])[$session->id] ?? null)?->title;
        $starts = \DateTimeImmutable::createFromInterface($session->starts_at);
        $line = static fn (string $step, ?ImportStepPlace $stepAt = null): LineDetails => new LineDetails($title, $starts, PluginReferenceType::Session, $session->id, $step, $stepAt);
        $atSource = "Correct it at {$sourceName}";
        $read = $this->readOf($record, $tally, $line($atSource, ImportStepPlace::Source));
        $links = $this->links->linksAmong($pluginId, ImportLinkType::Registration, array_map(strval(...), array_keys($read)));
        if ($session->canceled_at !== null) {
            // Nothing is brought to it and nothing linked is touched: one the source gives live that is not
            // linked yet is refused, the session listed once, and every other is unchanged.
            $listed = false;
            foreach ($read as $externalId => $one) {
                if (isset($links[(string) $externalId]) || $one['canceled']) {
                    $tally->count(ImportOutcome::Unchanged);

                    continue;
                }
                $tally->count(ImportOutcome::Refused);
                if (! $listed) {
                    $tally->difference(self::EVENT_LINE_TYPE, $record->externalId, self::EVENT_CANCELED_HERE, details: $line(self::NOTHING_TO_DO));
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
                $this->bringUpToDate($session, $linked[$link->localId()] ?? null, $reference, $one, $record->externalId, $over, $tally, $line, $atSource);
            } elseif (! $one['canceled']) {
                $this->bringOne($pluginId, $session, $reference, $one, $record->externalId, $tally, $line);
            } else {
                // Canceled at the source before it was ever brought: there is nothing to bring.
                $tally->count(ImportOutcome::Unchanged);
            }
        }
        $this->endGone($pluginId, $session, array_map(strval(...), array_keys($read)), $over, $tally, $line);
        $this->passOverEndedBefore($session, $sessionLink);
        $this->listOver($session, $record->externalId, $tally, $line);
    }

    /**
     * Pass over every session of a source that the import first brought after it had ended and
     * that has no claim yet, so none waits for attendance nobody here took (MIG-23), in one transaction. Run
     * once at the end of each whole run.
     *
     * @param  int  $pluginId  The source's plugin record.
     */
    public function passOverEveryEndedBefore(int $pluginId): void
    {
        $sessions = Session::query()
            ->select('sessions.*')
            ->join('import_links', 'import_links.session_id', '=', 'sessions.id')
            ->where('import_links.plugin_id', $pluginId)
            ->where('import_links.type', ImportLinkType::Event->value)
            ->whereColumn('sessions.ends_at', '<=', 'import_links.created_at')
            ->whereNotExists(static function (Builder $claims): void {
                $claims->selectRaw('1')->from(WorkingTable::AttendanceDueAnnouncements->value)->whereColumn('attendance_due_announcements.session_id', 'sessions.id');
            })
            ->orderBy('sessions.id')
            ->get()->all();
        if ($sessions === []) {
            return;
        }
        $this->connections->connection()->transaction(function () use ($sessions): void {
            foreach ($sessions as $session) {
                $this->attendance->passOver($session);
            }
        });
    }

    /**
     * The row keys of a session's live registrations that an import brought, as their links name them, in
     * one statement: those a run's notice of a move leaves out. None while a link cannot name a
     * registration.
     *
     * @param  Session  $session  The session.
     * @return list<int>
     */
    public function broughtOf(Session $session): array
    {
        if (! $this->ready()) {
            return [];
        }

        return array_values(array_map(intval(...), Registration::query()->where('session_id', $session->id)->whereNull('canceled_at')
            ->whereExists(fn (Builder $links): Builder => $this->registrationLinks($links))->pluck('id')->all()));
    }

    /**
     * Cancel every live registration of a session that an import brought, as one the source canceled is
     * ({@see Registrations::cancelBrought()}), and end every live link of a registration of the session as
     * gone, inside the open transaction: for a session the source deleted, which the run cancels here.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  Session  $session  The session.
     */
    public function endAllOf(int $pluginId, Session $session): void
    {
        if (! $this->ready()) {
            return;
        }
        foreach (Registration::query()->whereKey($this->broughtOf($session))->orderBy('id')->get() as $registration) {
            if (Registrations::wasBrought($registration)) {
                $this->registrations->cancelBrought($registration);
            }
        }
        $links = $this->columns->live(ImportLink::query())->where('plugin_id', $pluginId)->where('type', ImportLinkType::Registration->value)
            ->whereIn('registration_id', static fn (Builder $registrations): Builder => $registrations->select('id')->from('registrations')->where('session_id', $session->id))
            ->orderBy('id')->get();
        foreach ($links as $link) {
            $this->links->end($link, ImportLinkEnd::Gone);
        }
    }

    /**
     * What the comparison counts here of the registrations of the source's events a run read: the live
     * registrations of those sessions that a link of the source names, the live ones no link names, made here,
     * and the registrations not canceled checked in at them, each counted once, and its guests not
     * counted. Every figure is none while a link cannot name a
     * registration.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<string>  $sessionIds  The source's ids of the sessions read.
     * @return array{linked: int, madeHere: int, checkedIn: int}
     */
    public function figures(int $pluginId, array $sessionIds): array
    {
        $figures = ['linked' => 0, 'madeHere' => 0, 'checkedIn' => 0];
        if (! $this->ready()) {
            return $figures;
        }
        $sessionKeys = array_values(array_filter(array_map(static fn (ImportLink $link): ?int => $link->session_id, $this->links->linksAmong($pluginId, ImportLinkType::Event, $sessionIds)), static fn (?int $key): bool => $key !== null));
        foreach (array_chunk($sessionKeys, self::CHUNK) as $chunk) {
            $figures['linked'] += Registration::query()->whereIn('session_id', $chunk)->whereNull('canceled_at')
                ->whereExists(fn (Builder $links): Builder => $this->registrationLinks($links)->where('import_links.plugin_id', $pluginId))->count();
            $figures['madeHere'] += Registration::query()->whereIn('session_id', $chunk)->whereNull('canceled_at')
                ->whereNotExists(fn (Builder $links): Builder => $this->registrationLinks($links))->count();
            $figures['checkedIn'] += CheckIn::query()->whereNotNull('checked_in_at')
                ->whereIn('registration_id', static fn (Builder $registrations): Builder => $registrations->select('id')->from('registrations')->whereIn('session_id', $chunk)->whereNull('canceled_at'))
                ->distinct()->count('registration_id');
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
        $links->selectRaw('1')->from('import_links')->whereColumn('import_links.registration_id', 'registrations.id')->where('import_links.type', ImportLinkType::Registration->value);

        return $this->columns->live($links);
    }

    /**
     * Whether a session in full gives at least one registration that has an id and is not canceled at the
     * source: people registered for it there, so the source published it.
     *
     * @param  ImportedRecord  $record  The session in full.
     */
    public function holdsAny(ImportedRecord $record): bool
    {
        $fields = $record->fields;
        for ($index = 0; array_key_exists(ImportFields::registrationField($index, ImportFields::REGISTRATION_ID), $fields); $index++) {
            if (ImportFields::text($fields, ImportFields::registrationField($index, ImportFields::REGISTRATION_ID)) !== null
                && ($fields[ImportFields::registrationField($index, ImportFields::REGISTRATION_CANCELED)] ?? false) !== true) {
                return true;
            }
        }

        return false;
    }

    /**
     * The registrations a session in full gives, by the source's id for each, the first of each id kept, with
     * each one that cannot be read listed not placed.
     *
     * @param  ImportedRecord  $record  The session in full.
     * @param  ImportTally  $tally  What the run has done.
     * @param  LineDetails  $atSource  What a line of a registration that cannot be read says beside its reason.
     * @return array<string, array{person: ?string, guests: int, canceled: bool}>
     */
    private function readOf(ImportedRecord $record, ImportTally $tally, LineDetails $atSource): array
    {
        $fields = $record->fields;
        $read = [];
        for ($index = 0; array_key_exists(ImportFields::registrationField($index, ImportFields::REGISTRATION_ID), $fields); $index++) {
            $externalId = ImportFields::text($fields, ImportFields::registrationField($index, ImportFields::REGISTRATION_ID));
            if ($externalId === null) {
                $tally->unplaced(self::LINE_TYPE, $record->externalId, "This registration of the event {$record->externalId} gives no id, so it is not brought.", details: $atSource);

                continue;
            }
            if (isset($read[$externalId])) {
                continue;
            }
            $guests = ImportFields::amount($fields, ImportFields::registrationField($index, ImportFields::REGISTRATION_GUESTS));
            $canceled = $fields[ImportFields::registrationField($index, ImportFields::REGISTRATION_CANCELED)] ?? false;
            if ($guests === false || ($guests !== null && $guests < 0)) {
                $tally->unplaced(self::LINE_TYPE, $externalId, "This registration's guests are not a whole number, 0 or more, so it is not brought. It is a registration for the event {$record->externalId}.", details: $atSource);

                continue;
            }
            if (! is_bool($canceled)) {
                $tally->unplaced(self::LINE_TYPE, $externalId, "This registration does not say yes or no to whether it was canceled, so it is not brought. It is a registration for the event {$record->externalId}.", details: $atSource);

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
     * registration for the session already.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  Session  $session  The session.
     * @param  string  $externalId  The source's id for the registration.
     * @param  array{person: ?string, guests: int, canceled: bool}  $one  What was read of it.
     * @param  string  $sessionId  The source's id for the session.
     * @param  ImportTally  $tally  What the run has done.
     * @param  \Closure(string, ?ImportStepPlace=): LineDetails  $line  What a line of it says beside its reason, by its step.
     */
    private function bringOne(int $pluginId, Session $session, string $externalId, array $one, string $sessionId, ImportTally $tally, \Closure $line): void
    {
        $personLink = $one['person'] === null ? null : $this->links->find($pluginId, ImportLinkType::Person, $one['person']);
        $person = $personLink === null ? null : Person::query()->whereKey($personLink->localId())->first();
        if ($person === null) {
            $tally->unplaced(self::LINE_TYPE, $externalId, ($one['person'] === null ? 'This registration names no person, so it is not brought.' : 'The person of this registration is not placed.')." It is a registration for the event {$sessionId}.", details: $line(self::LINK_THE_PERSON_FIRST));

            return;
        }
        $brought = $this->registrations->bring($session, $person, $one['guests']);
        if ($brought instanceof Refusal) {
            if ($brought->code !== RefusalCode::AlreadyRegistered) {
                throw new \LogicException('A registration is brought or refused as already registered.');
            }
            $tally->difference(self::LINE_TYPE, $externalId, ($this->heldByBrought($session, $person) ? self::BROUGHT_TWICE : self::REGISTERED_HERE_TOO)." It is a registration for the event {$sessionId}.", $person->id, $line(self::NOTHING_TO_DO));
            $tally->count(ImportOutcome::Refused);

            return;
        }
        $this->links->link($pluginId, ImportLinkType::Registration, $externalId, $brought->id);
        $tally->count(ImportOutcome::Made);
        if ($one['guests'] > GuestRule::MOST) {
            $tally->difference(self::LINE_TYPE, $externalId, 'This registration brings more than '.GuestRule::MOST.' guests, so it brings '.GuestRule::MOST.' here.', $person->id, $line(self::NOTHING_TO_DO));
        }
    }

    /**
     * Whether the live registration a person holds for a session is one the import brought.
     *
     * @param  Session  $session  The session.
     * @param  Person  $person  The person.
     */
    private function heldByBrought(Session $session, Person $person): bool
    {
        return Registration::query()->where('session_id', $session->id)->where('person_id', $person->id)->whereNull('canceled_at')
            ->whereExists(fn (Builder $links): Builder => $this->registrationLinks($links))->exists();
    }

    /**
     * Bring a linked registration up to date: cancel it where the source canceled it and it is live here,
     * unless the session is over, which keeps it as history, or its person was checked in here, which is
     * this system's record, listed and left; leave it and count it refused for one canceled here that the source still gives live, and
     * otherwise bring its guests up to date where they differ.
     *
     * @param  Session  $session  The session.
     * @param  ?Registration  $registration  The registration it is linked to.
     * @param  string  $externalId  The source's id for it.
     * @param  array{person: ?string, guests: int, canceled: bool}  $one  What was read of it.
     * @param  string  $sessionId  The source's id for the session.
     * @param  bool  $over  Whether the session is over.
     * @param  ImportTally  $tally  What the run has done.
     * @param  \Closure(string, ?ImportStepPlace=): LineDetails  $line  What a line of it says beside its reason, by its step.
     * @param  string  $atSource  The step done at the source.
     */
    private function bringUpToDate(Session $session, ?Registration $registration, string $externalId, array $one, string $sessionId, bool $over, ImportTally $tally, \Closure $line, string $atSource): void
    {
        if ($registration === null || $registration->session_id !== $session->id) {
            $tally->count(ImportOutcome::Unchanged);
            $tally->difference(self::LINE_TYPE, $externalId, "This registration is linked to a registration of another event here, so the import leaves it. The source gives it for the event {$sessionId}.", details: $line($atSource, ImportStepPlace::Source));

            return;
        }
        if ($registration->canceled_at !== null) {
            if ($one['canceled']) {
                $tally->count(ImportOutcome::Unchanged);
            } else {
                $byTheSource = $registration->cancel_reason === Registrations::BROUGHT_CANCEL_REASON;
                $tally->refused(self::LINE_TYPE, $externalId, $byTheSource ? self::CANCELED_AT_SOURCE : self::CANCELED_HERE, $registration->person_id, $byTheSource ? $line('Register the person here if they should have the seat', ImportStepPlace::Here) : $line(self::NOTHING_TO_DO));
            }

            return;
        }
        if ($one['canceled']) {
            if ($over) {
                $tally->count(ImportOutcome::Unchanged);

                return;
            }
            if (CheckIn::query()->where('registration_id', $registration->id)->whereNotNull('checked_in_at')->exists()) {
                $tally->count(ImportOutcome::Unchanged);
                $tally->difference(self::LINE_TYPE, $externalId, self::CANCELED_CHECKED_IN, $registration->person_id, $line(self::NOTHING_TO_DO));

                return;
            }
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
     * End each registration of a session, linked from the source, that the session's list has stopped
     * giving, in the session's open transaction (MIG-3, MIG-22): one live here is canceled as one the source
     * canceled is ({@see Registrations::cancelBrought()}), its seat freed and nothing told, and its link ends
     * as gone, counted changed and listed by its person; one whose person was checked in here is this
     * system's record, listed and left; and of a session that is over, or one canceled already, the link
     * alone ends, nothing else of it changing. While the migration that lets a link end so is pending, each
     * is listed and left.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  Session  $session  The session.
     * @param  list<string>  $given  The source's ids of the registrations the session's list gives.
     * @param  bool  $over  Whether the session is over.
     * @param  ImportTally  $tally  What the run has done.
     * @param  \Closure(string, ?ImportStepPlace=): LineDetails  $line  What a line of it says beside its reason, by its step.
     */
    private function endGone(int $pluginId, Session $session, array $given, bool $over, ImportTally $tally, \Closure $line): void
    {
        $query = $this->columns->live(ImportLink::query())
            ->where('plugin_id', $pluginId)->where('type', ImportLinkType::Registration->value)
            ->whereIn('registration_id', static fn (Builder $registrations): Builder => $registrations->select('id')->from('registrations')->where('session_id', $session->id));
        if ($given !== []) {
            $query->whereNotIn('source_reference', $given);
        }
        $gone = $query->orderBy('id')->get()->all();
        if ($gone === []) {
            return;
        }
        $registrations = Registration::query()->whereKey(array_map(static fn (ImportLink $link): int => $link->localId(), $gone))->get()->keyBy('id');
        $checkedIn = array_fill_keys(CheckIn::query()->whereIn('registration_id', $registrations->keys()->all())->whereNotNull('checked_in_at')->pluck('registration_id')->all(), true);
        foreach ($gone as $link) {
            $registration = $registrations->get($link->localId());
            $person = $registration instanceof Registration ? $registration->person_id : null;
            if (! $this->links->canEndGone()) {
                $tally->difference(self::LINE_TYPE, $link->source_reference, sprintf(PeopleImport::UPGRADE_PENDING, 'this registration'), $person, $line(SessionImport::UNTIL_UPGRADED));

                continue;
            }
            if (! $over && isset($checkedIn[$link->localId()])) {
                $tally->count(ImportOutcome::Unchanged);
                $tally->difference(self::LINE_TYPE, $link->source_reference, self::GONE_CHECKED_IN, $person, $line(self::NOTHING_TO_DO));

                continue;
            }
            $live = ! $over && $registration instanceof Registration && $registration->canceled_at === null && Registrations::wasBrought($registration);
            if ($live) {
                $this->registrations->cancelBrought($registration);
            }
            $this->links->end($link, ImportLinkEnd::Gone);
            $tally->count($live ? ImportOutcome::Changed : ImportOutcome::Unchanged);
            if ($live) {
                $tally->difference(self::LINE_TYPE, $link->source_reference, self::GONE, $person, $line(self::NOTHING_TO_DO));
            }
        }
    }

    /**
     * Pass over a session the import first brought after it had ended, in the open
     * transaction, so its attendance is never due.
     *
     * @param  Session  $session  The session.
     * @param  ImportLink  $sessionLink  The session's link.
     */
    private function passOverEndedBefore(Session $session, ImportLink $sessionLink): void
    {
        if ($session->ends_at->getTimestamp() <= $sessionLink->created_at->getTimestamp()) {
            $this->attendance->passOver($session);
        }
    }

    /**
     * List a session whose seats taken are more than it has, with how many it is over.
     *
     * @param  Session  $session  The session.
     * @param  string  $sessionId  The source's id for it.
     * @param  ImportTally  $tally  What the run has done.
     * @param  \Closure(string, ?ImportStepPlace=): LineDetails  $line  What a line of it says beside its reason, by its step.
     */
    private function listOver(Session $session, string $sessionId, ImportTally $tally, \Closure $line): void
    {
        $limit = $this->rules->of([$session])[$session->id]->seats;
        $taken = $this->taken->of([$session->id])[$session->id] ?? 0;
        if ($limit !== null && $taken > $limit) {
            $over = $taken - $limit;
            $tally->difference(self::EVENT_LINE_TYPE, $sessionId, "This event's registrations take {$taken} seats of its {$limit}, {$over} more than it has. Every registration at the source is brought, so it stands full here.", details: $line(self::NOTHING_TO_DO));
        }
    }
}
