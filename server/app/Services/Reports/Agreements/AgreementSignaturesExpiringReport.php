<?php

declare(strict_types=1);

namespace App\Services\Reports\Agreements;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Documents\Document;
use App\Models\People\Person;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Agreements\AskedAgreements;
use App\Services\Memberships\MembershipDays;
use App\Services\People\PersonListing;
use App\Support\Memberships\Money;
use App\Support\People\PersonFilter;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * Whose signature expires soon, for a day (docs/design.md AGR-9, AGR-3, AGR-8, REP-4): each person on file
 * who is current in an agreement at the day's end and is not current any more at the end of the day some
 * days on, a row for each such agreement, with the first day they are not. The agreement is the one its
 * parameter names, or each agreement the areas at the top list as the lists stand when it is run
 * ({@see ReportAgreements}).
 * Whether a person is current at each moment is read from {@see AgreementSignatures} alone, so a signature's
 * lifetime, a day everyone must sign again by and an eighteenth birthday are all found by its one rule, and
 * none of them is worked out here. The days ahead are judged by the signatures on file now, so a run for a
 * past day counts a signature given after it there, as its description says.
 *
 * It holds personal data. Its permission reaches a person's own records and their child's, and the engine
 * keeps a caller who holds it only that way to the rows of the people it reaches. A run for a day before
 * today tells who was on file by then, which is of the class `admin` (REP-2). The people are read a batch
 * at a time. For each batch it asks whether they are current at the run's moment and at the window's end,
 * and then, for those who stop, each day's end in turn until each has stopped: each ask is three reads for
 * the whole batch (the versions, the signatures, the ages), so a batch costs at most the people, their
 * standings and, for each agreement, three reads for each day of the window, and nothing for each person.
 * It stores nothing.
 */
final readonly class AgreementSignaturesExpiringReport implements ReportDefinition
{
    /** How many people are read and judged together. */
    private const int BATCH = 500;

    /** The days ahead looked at where none are chosen. */
    private const int DEFAULT_DAYS = 30;

    /** The days ahead that may be chosen. */
    private const array DAYS = ['7', '14', '30', '60', '90'];

    /**
     * @param  MembershipStatuses  $standings  Where a person stood at a moment.
     * @param  PersonListing  $listing  The people on file, as the people list reads them.
     * @param  AgreementSignatures  $signatures  Whether a person is current at a moment.
     * @param  MembershipDays  $days  The end of each day ahead.
     * @param  ReportAgreements  $agreement  The agreements a run reads.
     * @param  AskedAgreements  $asked  Whom each agreement is asked of, read once for a run.
     */
    public function __construct(
        private MembershipStatuses $standings,
        private PersonListing $listing,
        private AgreementSignatures $signatures,
        private MembershipDays $days,
        private ReportAgreements $agreement,
        private AskedAgreements $asked,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'agreementSignaturesExpiring';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Signatures expiring';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'The people current at the end of a day in each agreement the areas at the top list, or in the one chosen, who stop being current within the days chosen, and the day each stops, by the signatures on file now: for a past day, a signature given after it counts. The lists are read as they stand when the report is run.';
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
            new ReportNumber('Agreement', 'The agreement chosen, or each agreement the areas at the top list as the lists stand when the report is run, by its title now; a row for each person and each agreement they stop being current in.'),
            new ReportNumber('Current', 'Whether every part the agreement takes of the person was signed and still counted at the end of a day, or now for today: their own signature for an adult, and their own and a parent\'s or guardian\'s for a person under 18.'),
            new ReportNumber('Expires on', 'The first day after the day of the run at whose end the person is no longer current, by the signatures on file now, those given after a past day of the run among them: a signature expiring, a day everyone must sign a newer version by, or turning 18, whichever comes first.'),
            new ReportNumber('Standing', 'Where the person stood at the end of the day, or now for today, from the memberships that covered them then and any suspension: the best of them, or none where nothing covered them.'),
        ];
    }

    /**
     * The agreement, how many days ahead, and where each stood.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            ReportAgreements::parameter(),
            new ReportParameter('withinDays', 'How many days after the day of the run to look; left out, '.self::DEFAULT_DAYS.'.', self::DAYS),
            ReportAgreements::standingParameter(),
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
            new ReportColumn('standing', 'Standing', ReportColumnType::Text, VisibilityClass::Account),
            ReportAgreements::column(),
            new ReportColumn('expiresOn', 'Expires on', ReportColumnType::Date),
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
     * The permission that reads a person's agreements.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MembersAgreementSignatureView, Permission::MembersAgreementSignatureMineView];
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
     * A past day tells who was on file by then, which the person's record keeps for admins.
     */
    #[\Override]
    public function pastDayClass(): VisibilityClass
    {
        return VisibilityClass::Admin;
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
     * The people on file at the query's moment who are current then in an agreement asked of them, its audience
     * read at the run (AGR-4, AGR-9), and stop within the days chosen, by the day each stops, then by name, then by the agreements' order. Every batch is read before the rows are ordered, since the
     * order is by the day. No agreement to read finds no rows.
     *
     * @param  ReportQuery  $query  The day and the parameters.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $agreements = $this->agreement->of($query);
        if ($agreements === []) {
            return [];
        }
        $titles = $this->agreement->titles($agreements);
        $within = (int) ($query->parameter('withinDays') ?? self::DEFAULT_DAYS);
        $only = $query->parameter('standing');
        $readers = $this->asked->readersOf($agreements);
        $found = [];
        $people = $this->listing->query(new PersonFilter)->where('created_at', '<=', $query->atText());
        foreach ($people->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<Person> $batch */
            $batch = array_values($chunk->all());
            $stopping = [];
            $stoppingPeople = [];
            foreach ($agreements as $order => $agreement) {
                $asked = $readers->among($batch, $agreement);
                foreach ($asked === [] ? [] : $this->stopping($asked, $agreement, $query, $within) as [$person, $day]) {
                    $stopping[] = [$person, $day, $order, $agreement];
                    $stoppingPeople[$person->id] = $person;
                }
            }
            if ($stopping === []) {
                continue;
            }
            $standings = $this->standings->getStatusesAt(array_values($stoppingPeople), $query->at);
            foreach ($stopping as [$person, $day, $order, $agreement]) {
                $standing = ReportAgreements::standingOf($standings[$person->id] ?? null);
                if ($only !== null && $standing !== $only) {
                    continue;
                }
                $found[] = [$day, $person->display_name, $person->id, $order, new ReportRowValues($person->publicId(), [
                    'person' => $person->display_name,
                    'standing' => $standing,
                    ReportAgreements::COLUMN => $titles[$agreement->id],
                    'expiresOn' => $day,
                ])];
            }
        }
        usort($found, static fn (array $one, array $other): int => [$one[0], $one[1], $one[2], $one[3]] <=> [$other[0], $other[1], $other[2], $other[3]]);

        return array_map(static fn (array $one): ReportRowValues => $one[4], array_slice($found, 0, $limit + 1));
    }

    /**
     * The people of a batch current at the query's moment and not at the end of the last day of the
     * window, each with the first day of the window at whose end they are not, found by asking each day's
     * end in turn of those not yet found.
     *
     * @param  list<Person>  $batch  The people.
     * @param  Document  $agreement  The agreement.
     * @param  ReportQuery  $query  The day of the run and its moment.
     * @param  int  $within  How many days after the run's day the window ends.
     * @return array<int, array{0: Person, 1: string}> By the people's row keys.
     */
    private function stopping(array $batch, Document $agreement, ReportQuery $query, int $within): array
    {
        $currentNow = $this->signatures->isCurrentByPerson($batch, $agreement, $query->at);
        $current = array_values(array_filter($batch, static fn (Person $person): bool => $currentNow[$person->id] ?? false));
        $last = self::dayAfter($query->to, $within);
        $atLast = $this->signatures->isCurrentByPerson($current, $agreement, $this->days->momentOf($last));
        $open = array_values(array_filter($current, static fn (Person $person): bool => ! ($atLast[$person->id] ?? true)));
        $stopping = [];
        for ($offset = 1; $offset < $within && $open !== []; $offset++) {
            $day = self::dayAfter($query->to, $offset);
            $then = $this->signatures->isCurrentByPerson($open, $agreement, $this->days->momentOf($day));
            $still = [];
            foreach ($open as $person) {
                if ($then[$person->id] ?? true) {
                    $still[] = $person;
                } else {
                    $stopping[$person->id] = [$person, $day];
                }
            }
            $open = $still;
        }
        foreach ($open as $person) {
            $stopping[$person->id] = [$person, $last];
        }

        return $stopping;
    }

    /**
     * The day some days after a day.
     *
     * @param  string  $day  The day, `Y-m-d`.
     * @param  int  $days  How many days after.
     *
     * @throws \LogicException When the day is not `Y-m-d`.
     */
    private static function dayAfter(string $day, int $days): string
    {
        $start = \DateTimeImmutable::createFromFormat('!Y-m-d', $day, new \DateTimeZone('UTC'));
        if ($start === false) {
            throw new \LogicException("{$day} is not a day written Y-m-d.");
        }

        return $start->modify("+{$days} days")->format('Y-m-d');
    }
}
