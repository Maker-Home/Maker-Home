<?php

declare(strict_types=1);

namespace App\Services\Reports\Lists;

use App\Contracts\People\PersonRecords;
use App\Contracts\Reports\ListReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Ledger\LedgerInvoiceState;
use App\Enums\Ledger\LedgerInvoiceType;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Http\Requests\Invoices\ListInvoicesRequest;
use App\Models\Ledger\Invoice;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PayerLegalNames;
use App\Services\Ledger\PayerSight;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\PageRequest;
use App\Support\Ledger\InvoiceFilter;
use App\Support\Ledger\LedgerReferences;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The list of invoices, declared as a report (docs/design.md REP-3, ADM-1), so it can be saved as a view,
 * exported and sent on a schedule: the invoices the list `listInvoices` gives, under its filters by the
 * same names, the newest first, walked through the ledger's own reader a page at a time. It needs the
 * permission that lists invoices, and holds personal data. Every field of an invoice is of the class
 * `money` and its payer is named, so a row is kept only for a caller who sees the money and the name of
 * its payer, and a run given any filter filters on a field of the class `money` (SEC-10). A run for a day
 * before today holds the invoices raised by that day's end; where each stands, and what it comes to and
 * owes, are as the ledger's reader answers them now.
 */
final readonly class InvoiceListReport implements ListReport
{
    /**
     * @param  LedgerReader  $reader  The ledger.
     * @param  PersonRecords  $people  The payer asked for.
     * @param  MembershipDays  $days  Today, and the day of a moment.
     * @param  ListFilters  $filters  Checks the filters by the list's own rules.
     * @param  PayerLegalNames  $legalNames  The payer's legal name each invoice keeps.
     */
    public function __construct(
        private LedgerReader $reader,
        private PersonRecords $people,
        private MembershipDays $days,
        private ListFilters $filters,
        private PayerLegalNames $legalNames,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'invoiceList';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Invoices';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every invoice raised by the end of a day, with its payer, its type, its status and what it comes to and owes.';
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
            new ReportNumber('On file', 'An invoice is on file from the moment it was raised. A run for a day before today holds the invoices raised by the end of that day.'),
            new ReportNumber('Payer', 'The person who pays the invoice now, as the ledger names them.'),
            new ReportNumber('Status', 'Where the invoice stands now, from the ledger: open, part paid, paid, or void. Its total, what is owed and whether it is overdue are as they stand now too.'),
            new ReportNumber('Total', 'What its lines come to with their taxes, the lines that give back taken off.'),
            new ReportNumber('Owed', 'What is still owed on it: its total less what was voided, waived and paid.'),
            new ReportNumber('Overdue', 'Something is owed on it and its due day is before today.'),
        ];
    }

    /**
     * The filters of the list of invoices, by their names there.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [
            new ReportParameter('personId', 'Only the invoices this person pays now, by their id.', filters: VisibilityClass::Money, asks: VisibilityClass::Name->seenWith()),
            new ReportParameter('type', 'Only the invoices of this type.', array_map(static fn (LedgerInvoiceType $type): string => $type->value, LedgerInvoiceType::cases()), filters: VisibilityClass::Money),
            new ReportParameter('state', 'Only the invoices with this status now.', array_map(static fn (LedgerInvoiceState $state): string => $state->value, LedgerInvoiceState::cases()), filters: VisibilityClass::Money),
            new ReportParameter('raisedFrom', 'Only the invoices raised at or after this moment, written as ISO 8601 with its offset.', filters: VisibilityClass::Money),
            new ReportParameter('raisedBefore', 'Only the invoices raised before this moment, written as ISO 8601 with its offset.', filters: VisibilityClass::Money),
            ReportParameter::datePreset(ListInvoicesRequest::class, filters: VisibilityClass::Money),
            new ReportParameter('overdue', 'Only the overdue invoices, with true; only those not overdue, with false.', ['true', 'false'], filters: VisibilityClass::Money),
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
            new ReportColumn('reference', 'Invoice', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('payer', 'Payer', ReportColumnType::Text, VisibilityClass::Name),
            new ReportColumn('payerLegalName', 'Payer\'s legal name', ReportColumnType::Text, VisibilityClass::Profile),
            new ReportColumn('type', 'Type', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('state', 'Status', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('raisedOn', 'Raised on', ReportColumnType::Date, VisibilityClass::Money),
            new ReportColumn('dueOn', 'Due on', ReportColumnType::Date, VisibilityClass::Money),
            new ReportColumn('total', 'Total', ReportColumnType::Money, VisibilityClass::Money),
            new ReportColumn('owed', 'Owed', ReportColumnType::Money, VisibilityClass::Money),
            new ReportColumn('overdue', 'Overdue', ReportColumnType::Boolean, VisibilityClass::Money),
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
     * The permission that lists invoices.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyInvoiceView];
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
     * What its list's operation asks for every record: the permissions that show the money and the name
     * of every payer.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function listPermissions(): array
    {
        return array_map(static fn (VisibilityClass $class): Permission => $class->seenWith(), PayerSight::NEEDED);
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
     * A row tells that its payer was invoiced, which is their money.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Money;
    }

    /**
     * A past day tells when each invoice was raised, which is of the class its rows already ask.
     */
    #[\Override]
    public function pastDayClass(): ?VisibilityClass
    {
        return null;
    }

    /**
     * It totals no money column.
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
     * The invoices the list gives under the filters, raised by the query's moment, the newest first: a
     * page of the ledger's reader at a time, each page's figures read together. A filter the list would
     * refuse, or a payer not on file, finds none.
     *
     * @param  ReportQuery  $query  The day, and the list's filters.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     *
     * @throws \LogicException Where the reader refuses a cursor it gave itself.
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        if (! $this->filters->accepts(new ListInvoicesRequest, $query->parameters)) {
            return [];
        }
        $payer = null;
        $personId = $query->parameter('personId');
        if ($personId !== null) {
            $payer = $this->people->find($personId);
            if ($payer === null) {
                return [];
            }
        }
        $type = $query->parameter('type');
        $state = $query->parameter('state');
        $overdue = $query->parameter('overdue');
        $filter = new InvoiceFilter(
            $payer,
            $type === null ? null : LedgerInvoiceType::from($type),
            $state === null ? null : LedgerInvoiceState::from($state),
            ListFilters::moment($query->parameter('raisedFrom')),
            ListFilters::before(ListFilters::moment($query->parameter('raisedBefore')), $query->at),
            $overdue === null ? null : $overdue === 'true',
        );
        $today = $this->days->today();
        $rows = [];
        $cursor = null;
        do {
            $page = $this->reader->invoices($filter, new PageRequest($cursor, PageRequest::MAXIMUM_LIMIT));
            if ($page instanceof Refusal) {
                throw new \LogicException('The ledger refused a cursor of its own list of invoices.');
            }
            $summaries = $this->reader->invoiceSummaries(array_map(static fn (Invoice $invoice): string => $invoice->public_id, $page->items));
            foreach ($page->items as $invoice) {
                $summary = $summaries[$invoice->public_id] ?? null;
                if ($summary === null) {
                    continue;
                }
                $rows[] = new ReportRowValues($summary->payer->publicId(), [
                    'reference' => LedgerReferences::of($invoice->public_id),
                    'payer' => $summary->payer->display_name,
                    'payerLegalName' => $this->legalNames->keptFor($invoice, $summary->payer),
                    'type' => $invoice->type->value,
                    'state' => $summary->state->value,
                    'raisedOn' => $this->days->dayOf($summary->raisedAt),
                    'dueOn' => $invoice->due_on,
                    'total' => new Money($summary->total, $summary->currency),
                    'owed' => new Money($summary->owed, $summary->currency),
                    'overdue' => $summary->owed > 0 && $invoice->due_on < $today,
                ]);
                if (count($rows) > $limit) {
                    return $rows;
                }
            }
            $cursor = $page->nextCursor;
        } while ($cursor !== null);

        return $rows;
    }
}
