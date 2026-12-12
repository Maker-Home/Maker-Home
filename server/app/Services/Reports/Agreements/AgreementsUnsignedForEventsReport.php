<?php

declare(strict_types=1);

namespace App\Services\Reports\Agreements;

use App\Contracts\Reports\WholeReport;
use App\Enums\Agreements\AgreementSigner;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Documents\Document;
use App\Models\Documents\DocumentVersion;
use App\Models\Events\Event;
use App\Models\Events\EventMeeting;
use App\Models\People\Person;
use App\Models\Registrations\Registration;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Events\EventRules;
use App\Services\Registrations\RegistrationChecks;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who is registered for a coming event and has not signed what it asks, for a day (docs/design.md AGR-9,
 * AGR-4, AGR-5, AGR-8, REP-4): for each registration confirmed and not canceled at the run's moment, for an
 * event not canceled whose next meeting starts after that moment and within the days chosen, a row for each
 * document the event asks of which its person still has a part to sign then, by the meeting's start, then
 * by name, then by the document's order. What an event asks is read as the lists stand when the report is
 * run, from {@see RegistrationChecks::askedOfEach()}, the one read registration and check-in make, so an
 * event that asks nothing gives no row; who still signs is read from {@see AgreementSignatures} alone.
 *
 * It holds personal data. A row is about a registration as well as its person, and the engine's check of a
 * row asks only of the person, so it is run only by a caller who holds the permission that lists every
 * event's registrations for every record ({@see WholeReport}): an instructor who reads the roster of their
 * own classes alone is refused, never given a list kept to some events. The registrations are read a batch
 * at a time, each batch's people, events, what its events ask and the parts read together, so a run costs a
 * few reads for each batch and none for each event or each person. It stores nothing.
 */
final readonly class AgreementsUnsignedForEventsReport implements WholeReport
{
    /** How many registrations are read together. */
    private const int BATCH = 500;

    /** The days ahead looked at where none are chosen. */
    private const int DEFAULT_DAYS = 14;

    /** The days ahead that may be chosen. */
    private const array DAYS = ['7', '14', '30'];

    /**
     * @param  RegistrationChecks  $checks  What each event asks to be signed.
     * @param  AgreementSignatures  $signatures  Who still signs.
     * @param  EventRules  $rules  Each event's title.
     */
    public function __construct(
        private RegistrationChecks $checks,
        private AgreementSignatures $signatures,
        private EventRules $rules,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'agreementsUnsignedForEvents';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Unsigned for coming events';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Each confirmed registration for an event starting within the days chosen, and each document the event asks that its person has not signed. What each event asks is read as it stands when the report is run.';
    }

    /**
     * What its words mean.
     *
     * @return list<ReportNumber>
     */
    #[\Override]
    public function numbers(): array
    {
        return [
            new ReportNumber('Registration', 'A registration with nothing left to pay that is not canceled, for an event that is not canceled and asks something to be signed, at the end of the day, or now for today.'),
            new ReportNumber('Starts', 'The start of the event\'s next meeting after the end of the day, or now for today, within the days chosen.'),
            new ReportNumber('Agreement', 'A document the event asks to be signed, by its title now: the agreements its place requires and its course\'s documents, as they stand when the report is run.'),
            new ReportNumber('Still to sign', 'The parts of the document not signed or no longer counting then, the person\'s own first, then the guardian\'s for a person under 18.'),
        ];
    }

    /**
     * How many days ahead.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter('withinDays', 'How many days ahead of the day of the run to look; left out, '.self::DEFAULT_DAYS.'.', self::DAYS),
        ];
    }

    /**
     * Its columns.
     *
     * @return list<ReportColumn>
     */
    #[\Override]
    public function columns(): array
    {
        return [
            new ReportColumn('person', 'Person', ReportColumnType::Text),
            new ReportColumn('event', 'Event', ReportColumnType::Text),
            new ReportColumn('startsAt', 'Starts', ReportColumnType::Text),
            ReportAgreements::column(),
            new ReportColumn('stillToSign', 'Still to sign', ReportColumnType::Text),
        ];
    }

    /**
     * It is run for a day.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Day;
    }

    /**
     * It compares no periods.
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return false;
    }

    /**
     * The permission that lists every event's registrations and what each registrant has left to sign.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::EventsEventRegistrationView];
    }

    /**
     * It holds personal data.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return true;
    }

    /**
     * It is light.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * A row tells a person's name.
     */
    #[\Override]
    public function rowClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * A past day tells nothing more than a registration's row does.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * It has no money column.
     *
     * @param  ReportQuery  $query  The query.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return [];
    }

    /**
     * Each document an event coming within the days chosen asks that a registrant still signs, by the next
     * meeting's start, then by name, then by the document's order, a batch at a time.
     *
     * @param  ReportQuery  $query  The day and the parameters.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $within = (int) ($query->parameter('withinDays') ?? self::DEFAULT_DAYS);
        $at = $query->atText();
        $until = $query->at->modify("+{$within} days")->format(AgreementSignatures::MOMENT_FORMAT);
        $asks = [];
        $rows = [];
        foreach ($this->registrations($at, $until)->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<Registration> $batch */
            $batch = array_values($chunk->all());
            /** @var array<int, Person> $people */
            $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $batch))))->get()->keyBy('id')->all();
            /** @var array<int, Event> $events */
            $events = Event::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->event_id, $batch))))->get()->keyBy('id')->all();
            $unasked = array_values(array_filter($events, static fn (Event $event): bool => ! array_key_exists($event->id, $asks)));
            if ($unasked !== []) {
                $asks = $this->checks->askedOfEach($unasked) + $asks;
            }
            $rules = $this->rules->of(array_values($events));
            foreach ($this->stillToSign($batch, $people, $asks, $query->at) as [$registration, $asked, $missing]) {
                $person = $people[$registration->person_id] ?? throw new \LogicException('A registration is for a person on file.');
                $start = $registration->getAttribute('next_start');
                if (! $start instanceof \DateTimeInterface) {
                    throw new \LogicException('A registration of the report has a meeting to come.');
                }
                $rows[] = new ReportRowValues($person->publicId(), [
                    'person' => $person->display_name,
                    'event' => $rules[$registration->event_id]->title,
                    'startsAt' => ReportAgreements::moment($start),
                    ReportAgreements::COLUMN => $asked['version']->title,
                    'stillToSign' => ReportAgreements::parts($missing),
                ]);
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
        }

        return $rows;
    }

    /**
     * The registrations confirmed and not canceled at a moment, for an event not canceled then, with a
     * meeting that starts after the moment and by a later one, each with its next meeting's start, by
     * that start, then by its person's name, then by row key.
     *
     * @param  string  $at  The moment, as a database compares it.
     * @param  string  $until  The latest start, as a database compares it.
     * @return Builder<Registration>
     */
    private function registrations(string $at, string $until): Builder
    {
        $coming = static fn (): Builder => EventMeeting::query()->whereColumn('event_meetings.event_id', 'event_registrations.event_id')->where('event_meetings.starts_at', '>', $at);

        return Registration::query()->select('event_registrations.*')
            ->selectSub($coming()->selectRaw('min(event_meetings.starts_at)'), 'next_start')
            ->join('people', 'people.id', '=', 'event_registrations.person_id')
            ->join('events', 'events.id', '=', 'event_registrations.event_id')
            ->whereNotNull('event_registrations.confirmed_at')->where('event_registrations.confirmed_at', '<=', $at)
            ->where(static fn (Builder $open): Builder => $open->whereNull('event_registrations.canceled_at')->orWhere('event_registrations.canceled_at', '>', $at))
            ->where(static fn (Builder $open): Builder => $open->whereNull('events.canceled_at')->orWhere('events.canceled_at', '>', $at))
            ->whereExists($coming()->selectRaw('1')->where('event_meetings.starts_at', '<=', $until)->getQuery())
            ->withCasts(['next_start' => 'immutable_datetime'])
            ->orderBy('next_start')->orderBy('people.display_name')->orderBy('event_registrations.id');
    }

    /**
     * Each document each registration of a batch is asked that its person still has a part of to sign, at a
     * moment, in the batch's order and then each event's order of what it asks: a registration whose event
     * asks nothing gives none, one whose person is current in every document gives none, and a document not
     * asked of its person, its audience read at the run (AGR-4, AGR-9), gives none.
     *
     * @param  list<Registration>  $batch  The registrations.
     * @param  array<int, Person>  $people  Their people, by row key.
     * @param  array<int, list<array{document: Document, version: DocumentVersion}>>  $asks  What each event asks, by the events' row keys.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return list<array{0: Registration, 1: array{document: Document, version: DocumentVersion}, 2: non-empty-list<AgreementSigner>}>
     */
    private function stillToSign(array $batch, array $people, array $asks, \DateTimeImmutable $at): array
    {
        $documents = [];
        foreach ($batch as $registration) {
            foreach ($asks[$registration->event_id] ?? [] as $one) {
                $documents[$one['document']->id] = $one['document'];
            }
        }
        $askedOf = $documents === [] ? [] : $this->signatures->listRequired(array_values($people), array_values($documents));
        $asked = [];
        $of = [];
        foreach ($batch as $registration) {
            $person = $people[$registration->person_id] ?? null;
            if ($person === null) {
                continue;
            }
            foreach ($asks[$registration->event_id] ?? [] as $one) {
                if (! $askedOf[$person->id][$one['document']->id]) {
                    continue;
                }
                $asked[] = [$person, $one['document']];
                $of[] = [$registration, $one];
            }
        }
        $still = [];
        foreach ($this->signatures->partsOfEach($asked, $at) as $index => $parts) {
            if ($parts['stillToSign'] !== []) {
                $still[] = [$of[$index][0], $of[$index][1], $parts['stillToSign']];
            }
        }

        return $still;
    }
}
