<?php

declare(strict_types=1);

namespace App\Services\Recovery\Reports;

use App\Contracts\Reports\ReportDefinition;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Models\Ledger\Invoice;
use App\Models\Recovery\RecoveryCase;
use App\Services\Ledger\LedgerReader;
use App\Services\Recovery\RecoveryReader;
use App\Services\Reports\Money\MoneyReportWords;
use App\Support\Memberships\Money;
use App\Support\Recovery\RecoveryReportCase;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * Open failed payments (docs/design.md PAY-31, REP-4, REP-1, REP-2): each case of a failed payment open at
 * the end of a day, as it stood then by the one decider ({@see RecoveryReader::factsAt()}), the oldest due
 * first, with what it owed then. Its total is the amount at risk. It needs the permission that lists the
 * cases and names each payer as they are now, so it holds personal data. A row tells what its payer owed,
 * which is of the class `money` (SEC-10), as aged receivables' rows do. Every case is read in a fixed
 * number of statements ({@see RecoveryReportCases}).
 */
final readonly class RecoveryCaseListReport implements ReportDefinition
{
    /**
     * @param  RecoveryReportCases  $cases  The cases as they stood at the day's end.
     * @param  RecoveryReader  $reader  Who pays each case now, and its hold.
     * @param  LedgerReader  $ledger  The organization's currency.
     */
    public function __construct(
        private RecoveryReportCases $cases,
        private RecoveryReader $reader,
        private LedgerReader $ledger,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'recoveryCaseList';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Open failed payments';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Each failed payment still open at the end of a day, the oldest due first, with what it owed then.';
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
            new ReportNumber('Open', 'A case of a failed payment is open while it is neither recovered nor ended: retrying, waiting on the member, or with the admins, as it stood at the end of the day.'),
            new ReportNumber('Payer', 'Who pays for what the case is about now: a household\'s present payer for its membership, the payer it was opened for otherwise.'),
            new ReportNumber('For', 'What the first line of the case says.'),
            new ReportNumber('Cause', 'Why the payment failed, as the case was opened.'),
            new ReportNumber('Days overdue', 'Days from the due day of the case\'s oldest line to the day of the report, never below nothing.'),
            new ReportNumber('Owed', 'What the case\'s lines owed at the end of the day, read from the rows on file by then. The total is the amount at risk.'),
            new ReportNumber('On hold', 'Whether an admin held the case at the end of the day, for a hardship or a promise to pay whose day had not passed.'),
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
            new ReportColumn('payer', 'Payer', ReportColumnType::Text, VisibilityClass::Name),
            new ReportColumn('for', 'For', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('cause', 'Cause', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('status', 'Status', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('openedOn', 'Opened', ReportColumnType::Date, VisibilityClass::Money),
            new ReportColumn('daysOverdue', 'Days overdue', ReportColumnType::Integer, VisibilityClass::Money),
            new ReportColumn('owed', 'Owed', ReportColumnType::Money, VisibilityClass::Money, true),
            new ReportColumn('onHold', 'On hold', ReportColumnType::Boolean, VisibilityClass::Money),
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
     * It names each payer.
     */
    #[\Override]
    public function holdsPersonalData(): bool
    {
        return true;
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
     * A row tells what its payer owed, as a row of aged receivables does.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Money;
    }

    /**
     * A past day tells what was owed then, of the class its rows already ask, as aged receivables does.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * What every open case owed at the day's end: the amount at risk.
     *
     * @param  ReportQuery  $query  The day.
     * @return array<string, list<Money>>
     */
    #[\Override]
    public function moneyTotals(ReportQuery $query): array
    {
        $owed = array_sum(array_map(static fn (RecoveryReportCase $one): int => $one->facts->owedTogether(), $this->open($query)));

        return ['owed' => MoneyReportWords::totals([$this->ledger->currency() => $owed])];
    }

    /**
     * A row for each case open at the day's end, the oldest due first, then the oldest opened.
     *
     * @param  ReportQuery  $query  The day.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        $open = $this->open($query);
        $firstDue = $this->firstDueDays($open);
        usort($open, static fn (RecoveryReportCase $one, RecoveryReportCase $other): int => [$firstDue[$one->case->id] ?? $one->case->opened_on, $one->case->opened_at, $one->case->id] <=> [$firstDue[$other->case->id] ?? $other->case->opened_on, $other->case->opened_at, $other->case->id]);
        $open = array_slice($open, 0, $limit + 1);
        $payers = $this->reader->payersOf(array_map(static fn (RecoveryReportCase $one): RecoveryCase => $one->case, $open));
        $currency = $this->ledger->currency();
        $day = new \DateTimeImmutable($query->to);
        $rows = [];
        foreach ($open as $one) {
            $due = $firstDue[$one->case->id] ?? $one->case->opened_on;
            $payer = $payers[$one->case->id];
            $rows[] = new ReportRowValues($payer->publicId(), [
                'payer' => $payer->display_name,
                'for' => isset($one->facts->lines[0]) ? $one->facts->lines[0]->words : '',
                'cause' => RecoveryReportWords::cause($one->case->cause),
                'status' => RecoveryReportWords::standing($one->standing),
                'openedOn' => $one->case->opened_on,
                'daysOverdue' => $due >= $query->to ? 0 : (int) (new \DateTimeImmutable($due))->diff($day)->days,
                'owed' => new Money($one->facts->owedTogether(), $currency),
                'onHold' => $this->reader->holdInForce($one->facts) !== null,
            ]);
        }

        return $rows;
    }

    /**
     * The cases open at the day's end, as each stood then.
     *
     * @param  ReportQuery  $query  The day.
     * @return list<RecoveryReportCase>
     */
    private function open(ReportQuery $query): array
    {
        return array_values(array_filter($this->cases->read($this->cases->notClosedBy($query->at), $query->at), static fn (RecoveryReportCase $one): bool => $one->standing->isOpen()));
    }

    /**
     * The due day of each case's oldest line, by the invoices of its lines, read in one statement.
     *
     * @param  list<RecoveryReportCase>  $cases  The cases.
     * @return array<int, string> By the case's row key, `Y-m-d`; a case with no line is left out.
     */
    private function firstDueDays(array $cases): array
    {
        $invoiceKeys = [];
        foreach ($cases as $one) {
            foreach ($one->facts->lines as $line) {
                $invoiceKeys[] = $line->invoice_id;
            }
        }
        $due = $invoiceKeys === [] ? [] : Invoice::query()->whereIn('id', array_values(array_unique($invoiceKeys)))->pluck('due_on', 'id')->all();
        $first = [];
        foreach ($cases as $one) {
            foreach ($one->facts->lines as $line) {
                $day = $due[$line->invoice_id] ?? null;
                if (is_string($day) && (! isset($first[$one->case->id]) || $day < $first[$one->case->id])) {
                    $first[$one->case->id] = $day;
                }
            }
        }

        return $first;
    }
}
