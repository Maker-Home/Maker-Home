<?php

declare(strict_types=1);

namespace App\Services\Recovery\Reports;

use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Recovery\RecoveryCaseStanding;
use App\Enums\Recovery\RecoveryCause;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Memberships\Money;
use App\Support\Recovery\RecoveryReportCase;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * Recovery results (docs/design.md PAY-31, REP-4, REP-1, REP-2, REP-9): for the cases of failed payments
 * opened in a period, as they stood at its end by the one decider, a row for each cause and a row for all
 * of them: how many were recovered, ended unpaid or are still open, what failed and what was recovered,
 * the recovery rate, the median days to recover, the amount at risk and the amount lost. A case recovered
 * after the period's end counts as open in it. It compares periods. Its rows name nobody and yet tell
 * what failed of everyone's, so it is given only to a caller who lists every case ({@see WholeReport}).
 * Every case is read in a fixed number of statements ({@see RecoveryReportCases}).
 */
final readonly class RecoveryResultsReport implements WholeReport
{
    /** The words of the row for all causes. */
    private const string ALL = 'All causes';

    /**
     * @param  RecoveryReportCases  $cases  The cases as they stood at the period's end.
     * @param  LedgerReader  $ledger  The organization's currency.
     * @param  MembershipDays  $days  The organization's days.
     */
    public function __construct(
        private RecoveryReportCases $cases,
        private LedgerReader $ledger,
        private MembershipDays $days,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'recoveryResults';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Recovery results';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For the failed payments opened in a period, by cause: how many were recovered, ended unpaid or are still open, the recovery rate, the days to recover, and the amounts at risk and lost.';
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
            new ReportNumber('Opened', 'The cases of failed payments opened on the days of the period. Each is counted as it stood at the end of the period, read from the rows on file by then.'),
            new ReportNumber('Recovered', 'Cases whose lines all came to owe nothing by the end of the period: paid, or waived. A case recovered after the period\'s end counts as still open.'),
            new ReportNumber('Ended unpaid', 'Cases an admin closed, or whose membership or service ended, with something still owed.'),
            new ReportNumber('Still open', 'Cases neither recovered nor ended at the end of the period: retrying, waiting on the member, or with the admins.'),
            new ReportNumber('Failed', 'What the lines of the cases owed at the moment each case opened.'),
            new ReportNumber('Recovered amount', 'What failed of the cases that were recovered.'),
            new ReportNumber('Recovery rate', 'The recovered amount over the failed amount, as a percentage. Empty where nothing failed.'),
            new ReportNumber('Median days to recover', 'The middle number of days from the day a recovered case opened to the day its last line came to owe nothing; halfway between the two in the middle for an even number of cases. Empty where none was recovered.'),
            new ReportNumber('At risk', 'What the cases still open owed at the end of the period.'),
            new ReportNumber('Lost', 'What the cases that ended unpaid still owed when each ended: when an admin closed it, just before what was left of its lines was voided, or at the end of the period where what it was for ended and nothing was voided yet.'),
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
            new ReportColumn('cause', 'Cause', ReportColumnType::Text),
            new ReportColumn('opened', 'Opened', ReportColumnType::Integer),
            new ReportColumn('recovered', 'Recovered', ReportColumnType::Integer),
            new ReportColumn('endedUnpaid', 'Ended unpaid', ReportColumnType::Integer),
            new ReportColumn('stillOpen', 'Still open', ReportColumnType::Integer),
            new ReportColumn('failedAmount', 'Failed', ReportColumnType::Money),
            new ReportColumn('recoveredAmount', 'Recovered amount', ReportColumnType::Money),
            new ReportColumn('recoveryRate', 'Recovery rate', ReportColumnType::Text),
            new ReportColumn('medianDaysToRecover', 'Median days to recover', ReportColumnType::Text),
            new ReportColumn('atRisk', 'At risk', ReportColumnType::Money),
            new ReportColumn('lost', 'Lost', ReportColumnType::Money),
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
     * It sets the period before beside its own (REP-9).
     */
    #[\Override]
    public function comparesPeriods(): bool
    {
        return true;
    }

    /**
     * The permission that lists the cases of failed payments.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyRecoveryCaseView];
    }

    /**
     * Its rows name nobody.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return false;
    }

    /**
     * It is light: it reads the cases in a fixed number of statements.
     */
    #[\Override]
    public function isHeavy(): bool
    {
        return false;
    }

    /**
     * A row names nobody; it tells money.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Money;
    }

    /**
     * A past day tells nothing more.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * It totals no column: its row for all causes is its total, since a rate and a median do not add up.
     *
     * @param  ReportQuery  $query  The period.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        return [];
    }

    /**
     * A row for each cause that a case of the period was opened for, in the order of the causes, then the
     * row for all of them, which is always given.
     *
     * @param  ReportQuery  $query  The period.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $read = $this->cases->read($this->cases->openedIn($query->from, $query->to, $query->at), $query->at);
        $rows = [];
        foreach (RecoveryCause::cases() as $cause) {
            $ofCause = array_values(array_filter($read, static fn (RecoveryReportCase $one): bool => $one->case->cause === $cause));
            if ($ofCause !== []) {
                $rows[] = $this->row(RecoveryReportWords::cause($cause), $ofCause);
            }
        }
        $rows[] = $this->row(self::ALL, $read);

        return array_slice($rows, 0, $limit + 1);
    }

    /**
     * The row of some cases.
     *
     * @param  string  $words  What the row is of.
     * @param  list<RecoveryReportCase>  $cases  The cases.
     */
    private function row(string $words, array $cases): ReportRowValues
    {
        $currency = $this->ledger->currency();
        $count = static fn (RecoveryCaseStanding ...$standings): int => count(array_filter($cases, static fn (RecoveryReportCase $one): bool => in_array($one->standing, $standings, true)));
        $sum = static fn (\Closure $of, RecoveryCaseStanding ...$standings): int => array_sum(array_map($of, array_filter($cases, static fn (RecoveryReportCase $one): bool => $standings === [] || in_array($one->standing, $standings, true))));
        $failed = $sum(static fn (RecoveryReportCase $one): int => $one->failed);
        $recovered = $sum(static fn (RecoveryReportCase $one): int => $one->failed, RecoveryCaseStanding::Recovered);
        $days = [];
        foreach ($cases as $one) {
            if ($one->recoveredAt !== null) {
                $days[] = max(0, (int) (new \DateTimeImmutable($one->case->opened_on))->diff(new \DateTimeImmutable($this->days->dayOf($one->recoveredAt)))->days);
            }
        }
        $open = [RecoveryCaseStanding::Retrying, RecoveryCaseStanding::WaitingOnMember, RecoveryCaseStanding::WithAdmins];

        return new ReportRowValues(null, [
            'cause' => $words,
            'opened' => count($cases),
            'recovered' => $count(RecoveryCaseStanding::Recovered),
            'endedUnpaid' => $count(RecoveryCaseStanding::Ended),
            'stillOpen' => $count(...$open),
            'failedAmount' => new Money($failed, $currency),
            'recoveredAmount' => new Money($recovered, $currency),
            'recoveryRate' => RecoveryReportWords::rate($recovered, $failed),
            'medianDaysToRecover' => RecoveryReportWords::median($days),
            'atRisk' => new Money($sum(static fn (RecoveryReportCase $one): int => $one->details->owedTogether(), ...$open), $currency),
            'lost' => new Money($sum(static fn (RecoveryReportCase $one): int => $one->lost, RecoveryCaseStanding::Ended), $currency),
        ]);
    }
}
