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
use App\Support\Refusal;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;
use Illuminate\Database\Eloquent\Builder;

/**
 * Who is registered for a coming event and has not signed the waiver, for a day (docs/design.md AGR-9,
 * AGR-4, AGR-5, AGR-8, REP-4): each registration confirmed and not canceled at the run's moment, for an
 * event not canceled that asks the waiver, whose next meeting starts after that moment and within the days
 * chosen, whose person still has a part of the waiver to sign then, by the meeting's start and then by
 * name. An event asks only the waiver, so it takes no agreement. Where the waiver is asked and none is set
 * up, every part is still to sign, as the roster answers it. Whether an event asks the waiver is read from
 * {@see RegistrationChecks::waiverVersion()}, and who still signs from {@see AgreementSignatures} alone.
 *
 * It holds personal data. A row is about a registration as well as its person, and the engine's check of a
 * row asks only of the person, so it is run only by a caller who holds the permission that lists every
 * event's registrations for every record ({@see WholeReport}): an instructor who reads the roster of their
 * own classes alone is refused, never given a list kept to some events. The registrations are read a batch
 * at a time, each batch's people, events and parts read together, and whether an event asks the waiver once
 * for each event, so a run costs a few reads for each batch and each event and none for each person. It
 * stores nothing.
 */
final readonly class WaiverUnsignedForEventsReport implements WholeReport
{
    /** How many registrations are read together. */
    private const int BATCH = 500;

    /** The days ahead looked at where none are chosen. */
    private const int DEFAULT_DAYS = 14;

    /** The days ahead that may be chosen. */
    private const array DAYS = ['7', '14', '30'];

    /**
     * @param  RegistrationChecks  $checks  Whether an event asks the waiver.
     * @param  AgreementSignatures  $signatures  Who still signs.
     * @param  EventRules  $rules  Each event's title.
     * @param  WaiverReportAgreement  $agreement  The waiver.
     */
    public function __construct(
        private RegistrationChecks $checks,
        private AgreementSignatures $signatures,
        private EventRules $rules,
        private WaiverReportAgreement $agreement,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'waiverUnsignedForEvents';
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
        return 'Each confirmed registration for an event that asks the waiver, starting within the days chosen, whose person has not signed.';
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
            new ReportNumber('Registration', 'A registration with nothing left to pay that is not canceled, for an event that is not canceled and asks the waiver, at the end of the day, or now for today.'),
            new ReportNumber('Starts', 'The start of the event\'s next meeting after the end of the day, or now for today, within the days chosen.'),
            new ReportNumber('Still to sign', 'The parts of the waiver not signed or no longer counting then, the person\'s own first, then the guardian\'s for a person under 18. Where no waiver is set up, every part.'),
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
            new ReportColumn('person', 'Person', ReportColumnType::Text, VisibilityClass::Name),
            new ReportColumn('event', 'Event', ReportColumnType::Text),
            new ReportColumn('startsAt', 'Starts', ReportColumnType::Text),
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
     * The permission that lists every event's registrations and whether the waiver is signed.
     */
    #[\Override]
    public function permission(): Permission
    {
        return Permission::EventsRegistrationViewAll;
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
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Name;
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
     * The registrations whose person still signs the waiver an event coming within the days chosen asks,
     * by the next meeting's start and then by name, a batch at a time.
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
        $waiver = $this->agreement->waiver();
        $asks = [];
        $rows = [];
        foreach ($this->registrations($at, $until)->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<Registration> $batch */
            $batch = array_values($chunk->all());
            /** @var array<int, Person> $people */
            $people = Person::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->person_id, $batch))))->get()->keyBy('id')->all();
            /** @var array<int, Event> $events */
            $events = Event::query()->whereKey(array_values(array_unique(array_map(static fn (Registration $registration): int => $registration->event_id, $batch))))->get()->keyBy('id')->all();
            foreach ($events as $key => $event) {
                if (! array_key_exists($key, $asks)) {
                    $asks[$key] = $this->checks->waiverVersion($event);
                }
            }
            $rules = $this->rules->of(array_values($events));
            $parts = $this->stillToSign($batch, $people, $asks, $waiver, $query->at);
            foreach ($batch as $registration) {
                $missing = $parts[$registration->id] ?? [];
                if ($missing === []) {
                    continue;
                }
                $person = $people[$registration->person_id] ?? throw new \LogicException('A registration is for a person on file.');
                $start = $registration->getAttribute('next_start');
                if (! $start instanceof \DateTimeInterface) {
                    throw new \LogicException('A registration of the report has a meeting to come.');
                }
                $rows[] = new ReportRowValues($person->publicId(), [
                    'person' => $person->display_name,
                    'event' => $rules[$registration->event_id]->title,
                    'startsAt' => WaiverReportAgreement::moment($start),
                    'stillToSign' => WaiverReportAgreement::parts($missing),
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
     * Who still signs the waiver for each registration of a batch whose event asks it, at a moment, by the
     * registrations' row keys: every part where the waiver is asked and none is set up, as the roster
     * answers it; none for a registration whose event asks no waiver.
     *
     * @param  list<Registration>  $batch  The registrations.
     * @param  array<int, Person>  $people  Their people, by row key.
     * @param  array<int, DocumentVersion|Refusal|null>  $asks  The waiver each event asks, by the events' row keys.
     * @param  ?Document  $waiver  The waiver; null where none is set up.
     * @param  \DateTimeImmutable  $at  The moment.
     * @return array<int, list<AgreementSigner>>
     */
    private function stillToSign(array $batch, array $people, array $asks, ?Document $waiver, \DateTimeImmutable $at): array
    {
        $asked = [];
        $unset = [];
        foreach ($batch as $registration) {
            $person = $people[$registration->person_id] ?? null;
            $ask = $asks[$registration->event_id] ?? null;
            if ($person === null || $ask === null) {
                continue;
            }
            if ($ask instanceof DocumentVersion && $waiver !== null) {
                $asked[$registration->id] = [$person, $waiver];
            } else {
                $unset[$registration->id] = $person;
            }
        }
        $missing = array_map(static fn (array $parts): array => $parts['stillToSign'], $this->signatures->partsOfEach($asked, $at));
        if ($unset !== []) {
            $byKey = [];
            foreach ($unset as $person) {
                $byKey[$person->id] = $person;
            }
            $every = $this->signatures->signersOfEach(array_values($byKey), $at);
            foreach ($unset as $key => $person) {
                $missing[$key] = $every[$person->id];
            }
        }

        return $missing;
    }
}
