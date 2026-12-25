<?php

declare(strict_types=1);

namespace App\Services\InstructorPay\Reports;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\InstructorPay\PersonEarningStatus;
use App\Enums\InstructorPay\PersonEarningType;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Services\InstructorPay\PersonEarningReader;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * Instructor pay owed at the end of a day (INS-8, INS-5, INS-6, PAY-79, REP-2): for each
 * instructor and class, what its approved lines on no payment came to then, pay and reimbursements each a row
 * of its own with its type, as the part's reader states each line's status at that moment
 * ({@see PersonEarningReader::ofStatusAt()}). A reimbursement whose request names no class is a row with
 * no class and no class date, since it is owed all the same (INS-4). A row whose lines come to nothing is
 * left out. It asks the permission that reads instructor pay, so an instructor who holds it
 * for their own reads their own rows, and it names each instructor, so it holds personal data. A row tells
 * what its instructor is owed, which is of the class `money`.
 */
final readonly class InstructorPayOwedReport implements ReportDefinition
{
    /**
     * @param  PersonEarningReader  $earnings  Each line's status at a moment.
     * @param  InstructorPayReportSessions  $sessions  The classes and people the lines name.
     */
    public function __construct(
        private PersonEarningReader $earnings,
        private InstructorPayReportSessions $sessions,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'instructorPayOwed';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Instructor pay owed';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'What each instructor was owed for each class at the end of a day, as pay and as reimbursements: approved and not paid.';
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
            ...InstructorPayReportWords::numbers(),
            new ReportNumber('Type', 'pay for the instructor\'s lines of pay, corrections included, or reimbursement for supplies paid back against a receipt, which is not pay.'),
            new ReportNumber('Class date', 'The day the class is on.'),
            new ReportNumber('Amount', 'What the instructor\'s lines for the class that were owed at the end of the day come to. A line below nothing, a correction after a payment, is taken off. A class whose lines come to nothing is not listed.'),
        ];
    }

    /**
     * It takes none.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [];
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
            new ReportColumn('instructor', 'Instructor', ReportColumnType::Text),
            new ReportColumn('class', 'Class', ReportColumnType::Text),
            new ReportColumn('type', 'Type', ReportColumnType::Text),
            new ReportColumn('classDate', 'Class date', ReportColumnType::Date),
            new ReportColumn('amount', 'Amount', ReportColumnType::Money, VisibilityClass::Money, true),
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
     * The permission that reads instructor pay.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyPersonEarningView, Permission::MoneyPersonEarningMineView];
    }

    /**
     * It names each instructor.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return true;
    }

    /**
     * It is light: it reads only the lines owed.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * A row tells what its instructor is owed.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Money;
    }

    /**
     * A past day tells what was owed then, of the class its rows already ask.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The total owed over every row, each currency apart.
     *
     * @param  ReportQuery  $query  The day.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return InstructorPayReportWords::totals(array_map(static fn (array $owed): array => ['amount' => new Money($owed['amount'], $owed['currency'])], $this->owed($query)), ['amount']);
    }

    /**
     * A row for each instructor, class, type and currency owed something, by instructor and then by class.
     *
     * @param  ReportQuery  $query  The day.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $owed = $this->owed($query);
        $people = $this->sessions->people(array_map(static fn (array $one): int => $one['personKey'], $owed));
        $sessions = $this->sessions->classes(array_map(static fn (array $one): int => $one['sessionKey'], $owed));
        $names = $this->sessions->names(array_values($sessions));
        $days = $this->sessions->startDays($sessions);
        $found = [];
        foreach ($owed as $one) {
            $person = $people[$one['personKey']] ?? null;
            if ($person === null) {
                continue;
            }
            $session = $names[$one['sessionKey']][0] ?? '';
            $found[] = [[$person->display_name, $person->id, $session, $one['sessionKey'], $one['type'], $one['currency']], new ReportRowValues($person->publicId(), [
                'instructor' => $person->display_name,
                'class' => $session,
                'type' => $one['type'],
                'classDate' => $days[$one['sessionKey']] ?? null,
                'amount' => new Money($one['amount'], $one['currency']),
            ])];
        }
        usort($found, static fn (array $one, array $other): int => $one[0] <=> $other[0]);

        return array_map(static fn (array $one): ReportRowValues => $one[1], array_slice($found, 0, $limit + 1));
    }

    /**
     * What each instructor was owed for each class at the query's moment, as pay and as reimbursements, in
     * each currency, where it is not nothing; a reimbursement line that names no class under a class key of
     * nothing.
     *
     * @param  ReportQuery  $query  The day.
     * @return list<array{personKey: int, sessionKey: int, type: string, currency: string, amount: int}>
     */
    private function owed(ReportQuery $query): array
    {
        $sums = [];
        $lines = $this->earnings->ofStatusAt(PersonEarningStatus::Approved, $query->at, $query->to)->where('amount', '<>', 0)->toBase()->get(['person_id', 'session_id', 'type', 'currency', 'amount'])->all();
        foreach ($lines as $line) {
            /** @var object{person_id: int|string, session_id: int|string|null, type: string, currency: string, amount: int|string} $line */
            $type = $line->type === PersonEarningType::Reimbursement->value ? PersonEarningType::Reimbursement->value : PersonEarningType::Pay->value;
            $sessionKey = $line->session_id === null ? 0 : (int) $line->session_id;
            $key = "{$line->person_id}\0{$sessionKey}\0{$type}\0{$line->currency}";
            $sums[$key] ??= ['personKey' => (int) $line->person_id, 'sessionKey' => $sessionKey, 'type' => $type, 'currency' => $line->currency, 'amount' => 0];
            $sums[$key]['amount'] += (int) $line->amount;
        }

        return array_values(array_filter($sums, static fn (array $one): bool => $one['amount'] !== 0));
    }
}
