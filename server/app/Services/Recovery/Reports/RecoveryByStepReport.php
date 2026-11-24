<?php

declare(strict_types=1);

namespace App\Services\Recovery\Reports;

use App\Contracts\Reports\WholeReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Recovery\RecoveryFixStep;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Services\Ledger\LedgerReader;
use App\Services\Reports\Money\MoneyReportWords;
use App\Support\Memberships\Money;
use App\Support\Recovery\RecoveryReportCase;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * What fixed failed payments (docs/design.md PAY-31, REP-4, REP-1, REP-2): for the cases of failed
 * payments recovered in a period, by the day their last line came to owe nothing, a row for each step
 * that led to the payment, the last thing done before it ({@see RecoveryFixStep}), with how many cases and
 * what they had failed. Its rows name nobody and yet tell what was paid of everyone's, so it is given only
 * to a caller who lists every case ({@see WholeReport}). Every case is read in a fixed number of statements
 * ({@see RecoveryReportCases}).
 */
final readonly class RecoveryByStepReport implements WholeReport
{
    /**
     * @param  RecoveryReportCases  $cases  The cases recovered in the period.
     * @param  LedgerReader  $ledger  The organization's currency.
     */
    public function __construct(
        private RecoveryReportCases $cases,
        private LedgerReader $ledger,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'recoveryByStep';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'What fixed failed payments';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'For the failed payments recovered in a period, which step came last before the payment: a retry, a contact, a message, or none.';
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
            new ReportNumber('Recovered', 'A case of a failed payment is recovered on the day its last line came to owe nothing: paid, or waived. The cases recovered on the days of the period are counted.'),
            new ReportNumber('Retry', 'The charge that paid was a retry the schedule made on one of its days.'),
            new ReportNumber('Contact', 'Not a retry, and an admin logged a personal contact with the payer after the last message about the case and before the payment.'),
            new ReportNumber('Message', 'Neither of those, and a message about the case went to the payer before the payment.'),
            new ReportNumber('None', 'It was paid with nothing sent before it.'),
            new ReportNumber('Amount', 'What the lines of the cases owed at the moment each case opened.'),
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
            new ReportColumn('step', 'Step', ReportColumnType::Text),
            new ReportColumn('cases', 'Cases', ReportColumnType::Integer, totaled: true),
            new ReportColumn('amount', 'Amount', ReportColumnType::Money, totaled: true),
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
     * What the cases recovered in the period had failed, of every step.
     *
     * @param  ReportQuery  $query  The period.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        $amount = array_sum(array_map(static fn (RecoveryReportCase $one): int => $one->failed, $this->cases->recoveredIn($query->from, $query->at)));

        return ['amount' => MoneyReportWords::totals([$this->ledger->currency() => $amount])];
    }

    /**
     * A row for each step, in the order they are judged, whether or not a case is of it.
     *
     * @param  ReportQuery  $query  The period.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $recovered = $this->cases->recoveredIn($query->from, $query->at);
        $currency = $this->ledger->currency();
        $rows = [];
        foreach (RecoveryFixStep::cases() as $step) {
            $ofStep = array_filter($recovered, static fn (RecoveryReportCase $one): bool => $one->step === $step);
            $rows[] = new ReportRowValues(null, [
                'step' => $step->words(),
                'cases' => count($ofStep),
                'amount' => new Money(array_sum(array_map(static fn (RecoveryReportCase $one): int => $one->failed, $ofStep)), $currency),
            ]);
        }

        return array_slice($rows, 0, $limit + 1);
    }
}
