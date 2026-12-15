<?php

declare(strict_types=1);

namespace App\Services\InstructorPay\Reports;

use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\InstructorPay\PersonEarningType;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Sessions\Session;
use App\Services\InstructorPay\EarningFigures;
use App\Support\Memberships\Money;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * What each class took in, what its instructors earned, what was reimbursed to them and what was left, over
 * a period (docs/design.md INS-8, INS-4, PAY-79, REP-1, REP-2): a row for each class whose attendance was submitted on the period's days.
 * What it took in is read as the part works out the fees ({@see EarningFigures::feesCollected()}), its
 * materials fees counted, from the ledger's rows on file by the period's end, so a refund given after the
 * submission and by then moves it. What its instructors earned is every one of their lines of pay on file
 * by then, and what was reimbursed every one of their `reimbursement` lines, apart, since a reimbursement is
 * not earnings. A row is about a class and no one person, yet with one instructor it tells what that instructor
 * earned, so it is given only to a caller who reads instructor pay for everyone ({@see WholeReport}), and
 * it holds personal data.
 */
final readonly class ClassPayReport implements WholeReport
{
    /** The money columns, each totaled by currency. */
    private const array TOTALED = ['tookIn', 'earned', 'reimbursed', 'left'];

    /**
     * @param  InstructorPayReportSessions  $sessions  The classes and their lines.
     * @param  EarningFigures  $figures  The fees, as the part works them out.
     */
    public function __construct(
        private InstructorPayReportSessions $sessions,
        private EarningFigures $figures,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'classPay';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Class pay';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For each class whose attendance was submitted in a period: what it took in, what its instructors earned, what was reimbursed to them, and what was left.';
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
            new ReportNumber('Took in', 'What the class\'s seats and materials fees were paid less what was given back by the end of the period, before tax.'),
            new ReportNumber('Earned', 'Every line of pay of every instructor of the class on file at the end of the period, corrections included, approved or not; reimbursements are not counted. Empty, with what was left, where a line is in another currency than the fees.'),
            new ReportNumber('Reimbursed', 'Every reimbursement line of every instructor of the class on file at the end of the period, approved as made, a void netting its line: what was paid back for supplies against a receipt.'),
            new ReportNumber('Left', 'What it took in less what its instructors earned and what was reimbursed to them.'),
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
            new ReportColumn('class', 'Class', ReportColumnType::Text),
            new ReportColumn('program', 'Program', ReportColumnType::Text),
            new ReportColumn('tookIn', 'Took in', ReportColumnType::Money, totaled: true),
            new ReportColumn('earned', 'Earned', ReportColumnType::Money, totaled: true),
            new ReportColumn('reimbursed', 'Reimbursed', ReportColumnType::Money, totaled: true),
            new ReportColumn('left', 'Left', ReportColumnType::Money, totaled: true),
        ];
    }

    /**
     * It is run over a period.
     */
    #[\Override]
    public function period(): ReportPeriodType
    {
        return ReportPeriodType::Period;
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
     * The permission that reads instructor pay, which it asks for everyone.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyPersonEarningView];
    }

    /**
     * It tells what the instructors of each class earned.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return true;
    }

    /**
     * It is light: it reads only the classes submitted in the period.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * A row tells what was paid and earned.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Money;
    }

    /**
     * A past period tells nothing beyond its rows.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * The totals of what was taken in, earned and left over every class, each currency apart.
     *
     * @param  ReportQuery  $query  The period.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return InstructorPayReportWords::totals(array_map(static fn (ReportRowValues $row): array => $row->cells, $this->found($query)), self::TOTALED);
    }

    /**
     * A row for each class, in the order their attendance was submitted.
     *
     * @param  ReportQuery  $query  The period.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        return array_slice($this->found($query), 0, $limit + 1);
    }

    /**
     * Every row, in order.
     *
     * @param  ReportQuery  $query  The period.
     * @return list<ReportRowValues>
     */
    private function found(ReportQuery $query): array
    {
        $sessions = $this->sessions->submittedIn($query);
        if ($sessions === []) {
            return [];
        }
        $keys = array_map(static fn (Session $session): int => $session->id, $sessions);
        $tookIn = $this->figures->feesCollected($sessions, true, $query->at);
        $currency = $this->sessions->currency();
        $earned = [];
        $reimbursed = [];
        foreach ($this->sessions->lines($keys, $query) as $line) {
            if ($line->session_id === null) {
                continue;
            }
            if ($line->type === PersonEarningType::Reimbursement) {
                $reimbursed[$line->session_id][$line->currency] = ($reimbursed[$line->session_id][$line->currency] ?? 0) + $line->amount;
            } else {
                $earned[$line->session_id][$line->currency] = ($earned[$line->session_id][$line->currency] ?? 0) + $line->amount;
            }
        }
        $names = $this->sessions->names($sessions);
        $rows = [];
        foreach ($sessions as $session) {
            $byCurrency = $earned[$session->id] ?? [$currency => 0];
            $backByCurrency = $reimbursed[$session->id] ?? [$currency => 0];
            $sameCurrency = array_keys($byCurrency) === [$currency] && array_keys($backByCurrency) === [$currency];
            $took = new Money($tookIn[$session->id] ?? 0, $currency);
            $pay = new Money($byCurrency[$currency] ?? 0, $currency);
            $back = new Money($backByCurrency[$currency] ?? 0, $currency);
            $rows[] = new ReportRowValues(null, [
                'class' => $names[$session->id][0],
                'program' => $names[$session->id][1],
                'tookIn' => $took,
                'earned' => $sameCurrency ? $pay : null,
                'reimbursed' => $sameCurrency ? $back : null,
                'left' => $sameCurrency ? $took->minus($pay)->minus($back) : null,
            ]);
        }

        return $rows;
    }
}
