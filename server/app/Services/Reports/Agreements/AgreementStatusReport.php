<?php

declare(strict_types=1);

namespace App\Services\Reports\Agreements;

use App\Contracts\Memberships\MembershipStatuses;
use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\People\Person;
use App\Services\Agreements\AgreementSignatures;
use App\Services\Agreements\AskedAgreements;
use App\Services\People\PersonListing;
use App\Support\Memberships\Money;
use App\Support\People\PersonFilter;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * Who is current in each agreement and who is not, for a day (docs/design.md AGR-9, AGR-3, AGR-8, REP-4):
 * everyone on file by the day's end, by name, a row for each agreement in its order, with where each stood,
 * whether they were current in the agreement then, the parts still to sign, and the day they are asked to
 * sign again by. The agreement is the one its parameter names, or each agreement the areas at the top list
 * as the lists stand when it is run ({@see ReportAgreements}). Whether a person is current, and who still signs, is read
 * from {@see AgreementSignatures} alone, at the run's moment, so a person under 18 is current only with both
 * parts (AGR-8), and a signature stays in the report whatever is later deleted of its person.
 *
 * It holds personal data. Its permission reaches a person's own records and their child's, and the engine
 * keeps a caller who holds it only that way to the rows of the people it reaches. A run for a day before
 * today tells who was on file by then, which is of the class `admin` (REP-2). The people are read a batch
 * at a time, each batch's standings and parts read together and its days to sign again once for each
 * agreement, so a run costs a few reads for each batch and one more for each further agreement, and none for
 * each person. It stores nothing.
 */
final readonly class AgreementStatusReport implements ReportDefinition
{
    /** How many people are read and judged together. */
    private const int BATCH = 500;

    /**
     * @param  MembershipStatuses  $standings  Where a person stood at a moment.
     * @param  PersonListing  $listing  The people on file, as the people list reads them.
     * @param  AgreementSignatures  $signatures  Whether a person is current, and who still signs.
     * @param  ReportAgreements  $agreement  The agreements a run reads.
     * @param  AskedAgreements  $asked  Whom each agreement is asked of, read once for a run.
     */
    public function __construct(
        private MembershipStatuses $standings,
        private PersonListing $listing,
        private AgreementSignatures $signatures,
        private ReportAgreements $agreement,
        private AskedAgreements $asked,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'agreementStatus';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Agreement status';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Everyone on file by the end of a day, and whether each is current then in each agreement the areas at the top list, or in the one chosen. The lists are read as they stand when the report is run.';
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
            new ReportNumber('On file', 'A person is on file from the day their record was created. A record merged into another is not on file; the person it was merged into is.'),
            new ReportNumber('Agreement', 'The agreement chosen, or each agreement the areas at the top list as the lists stand when the report is run, by its title now; a row for each person and each agreement.'),
            new ReportNumber('Standing', 'Where the person stood at the end of the day, or now for today, from the memberships that covered them then and any suspension: the best of them, or none where nothing covered them.'),
            new ReportNumber('Current', 'Whether every part the agreement takes of the person was signed and still counted at the end of the day, or now for today: their own signature for an adult, and their own and a parent\'s or guardian\'s for a person under 18. A signature that ran out, or of a version everyone had to sign again by then, does not count.'),
            new ReportNumber('Still to sign', 'The parts not signed or no longer counting then, the person\'s own first, then the guardian\'s; empty where the person is current.'),
            new ReportNumber('Sign again by', 'The day by which a person current then must sign a newer version, where one was published that everyone must sign again; empty where none asks it.'),
        ];
    }

    /**
     * The agreement, whether each is current, and where each stood.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            ReportAgreements::parameter(),
            new ReportParameter('current', 'Only the people who are current, with true; only those who are not, with false.', ['true', 'false']),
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
            new ReportColumn('current', 'Current', ReportColumnType::Boolean),
            new ReportColumn('stillToSign', 'Still to sign', ReportColumnType::Text),
            new ReportColumn('signAgainBy', 'Sign again by', ReportColumnType::Date),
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
     * The people on file at the query's moment, by name, each judged in each agreement asked of them, its audience
     * read at the run (AGR-4, AGR-9), in the agreements' order, a batch at a time. No agreement to read finds no rows.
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
        $onlyCurrent = $query->parameter('current');
        $onlyStanding = $query->parameter('standing');
        $readers = $this->asked->readersOf($agreements);
        $rows = [];
        $people = $this->listing->query(new PersonFilter)->where('created_at', '<=', $query->atText());
        foreach ($people->lazy(self::BATCH)->chunk(self::BATCH) as $chunk) {
            /** @var list<Person> $batch */
            $batch = array_values($chunk->all());
            $standings = $this->standings->getStatusesAt($batch, $query->at);
            $asked = [];
            foreach ($batch as $person) {
                foreach ($agreements as $agreement) {
                    if (! $readers->asked($person, $agreement)) {
                        continue;
                    }
                    $asked[] = [$person, $agreement];
                }
            }
            $parts = $this->signatures->partsOfEach($asked, $query->at);
            $again = [];
            foreach ($agreements as $agreement) {
                $again[$agreement->id] = $this->signatures->askedToSignAgain($batch, $agreement, $query->at, $readers);
            }
            foreach ($asked as $index => [$person, $agreement]) {
                $standing = ReportAgreements::standingOf($standings[$person->id] ?? null);
                $missing = $parts[$index]['stillToSign'];
                $current = $missing === [];
                if (($onlyCurrent !== null && $current !== ($onlyCurrent === 'true')) || ($onlyStanding !== null && $standing !== $onlyStanding)) {
                    continue;
                }
                $rows[] = new ReportRowValues($person->publicId(), [
                    'person' => $person->display_name,
                    'standing' => $standing,
                    ReportAgreements::COLUMN => $titles[$agreement->id],
                    'current' => $current,
                    'stillToSign' => ReportAgreements::parts($missing),
                    'signAgainBy' => $again[$agreement->id][$person->id]['signAgainBy'] ?? null,
                ]);
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
        }

        return $rows;
    }
}
