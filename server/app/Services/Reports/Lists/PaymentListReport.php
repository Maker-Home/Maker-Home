<?php

declare(strict_types=1);

namespace App\Services\Reports\Lists;

use App\Contracts\People\PersonRecords;
use App\Contracts\Reports\ListReport;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Reports\ReportColumnType;
use App\Enums\Reports\ReportPeriodType;
use App\Http\Requests\Payments\ListPaymentsRequest;
use App\Models\Ledger\Payment;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PayerLegalNames;
use App\Services\Ledger\PayerSight;
use App\Support\Api\PageRequest;
use App\Support\Ledger\LedgerReferences;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use App\Support\Reports\ReportColumn;
use App\Support\Reports\ReportNumber;
use App\Support\Reports\ReportParameter;
use App\Support\Reports\ReportQuery;
use App\Support\Reports\ReportRowValues;

/**
 * The list of payments, declared as a report (docs/design.md REP-3, ADM-1), so it can be saved as a view,
 * exported and sent on a schedule: the payments the list `listPayments` gives, under its filter by the
 * same name, the newest first, walked through the ledger's own reader a page at a time. It needs the
 * permission that lists payments, and holds personal data. Every field of a payment is of the class
 * `money` and its payer is named, so a row is kept only for a caller who sees the money and the name of
 * its payer, and a run kept to one payer filters on a field of the class `money` (SEC-10). A run for a day
 * before today holds the payments recorded by that day's end; what their refunds gave back is as the
 * ledger's reader answers it now.
 */
final readonly class PaymentListReport implements ListReport
{
    /**
     * @param  LedgerReader  $reader  The ledger.
     * @param  PersonRecords  $people  The payer asked for.
     * @param  ListFilters  $filters  Checks the filter by the list's own rules.
     * @param  PayerLegalNames  $legalNames  The payer's legal name each payment keeps.
     */
    public function __construct(
        private LedgerReader $reader,
        private PersonRecords $people,
        private ListFilters $filters,
        private PayerLegalNames $legalNames,
    ) {}

    /**
     * Its key.
     */
    #[\Override]
    public function key(): string
    {
        return 'paymentList';
    }

    /**
     * Its name.
     */
    #[\Override]
    public function name(): string
    {
        return 'Payments';
    }

    /**
     * What it shows.
     */
    #[\Override]
    public function description(): string
    {
        return 'Every payment recorded by the end of a day, with its payer, its method, its amount and what its refunds gave back.';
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
            new ReportNumber('On file', 'A payment is on file from the moment it was recorded, which may be after the day it was received. A run for a day before today holds the payments recorded by the end of that day.'),
            new ReportNumber('Received on', 'The day the payment was received, as it was recorded.'),
            new ReportNumber('Refunded', 'What the refunds of the payment gave back, as they stand now.'),
        ];
    }

    /**
     * The filter of the list of payments, by its name there.
     *
     * @return list<ReportParameter>
     */
    #[\Override]
    public function parameters(): array
    {
        return [new ReportParameter('personId', 'Only the payments this person made, by their id.', filters: VisibilityClass::Money, asks: VisibilityClass::Name->seenWith())];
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
            new ReportColumn('reference', 'Payment', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('payer', 'Payer', ReportColumnType::Text, VisibilityClass::Name),
            new ReportColumn('payerLegalName', 'Payer\'s legal name', ReportColumnType::Text, VisibilityClass::Profile),
            new ReportColumn('method', 'Method', ReportColumnType::Text, VisibilityClass::Money),
            new ReportColumn('receivedOn', 'Received on', ReportColumnType::Date, VisibilityClass::Money),
            new ReportColumn('amount', 'Amount', ReportColumnType::Money, VisibilityClass::Money),
            new ReportColumn('refunded', 'Refunded', ReportColumnType::Money, VisibilityClass::Money),
            new ReportColumn('note', 'Note', ReportColumnType::Text, VisibilityClass::Money),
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
     * The permission that lists payments.
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyPaymentView];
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
     * A row tells that its payer paid, which is their money.
     */
    #[\Override]
    public function rowClass(): VisibilityClass
    {
        return VisibilityClass::Money;
    }

    /**
     * A past day tells when each payment was recorded, which is of the class its rows already ask.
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
     * The payments the list gives under the filter, recorded by the query's moment, the newest first: a
     * page of the ledger's reader at a time, each page's refunds read together. A filter the list would
     * refuse, or a payer not on file, finds none.
     *
     * @param  ReportQuery  $query  The day, and the list's filter.
     * @param  int  $limit  The most rows a run keeps.
     * @return list<ReportRowValues>
     *
     * @throws \LogicException Where the reader refuses a cursor it gave itself.
     */
    #[\Override]
    public function rows(ReportQuery $query, int $limit): array
    {
        if (! $this->filters->accepts(new ListPaymentsRequest, $query->parameters)) {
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
        $rows = [];
        $cursor = null;
        do {
            $page = $this->reader->payments($payer, new PageRequest($cursor, PageRequest::MAXIMUM_LIMIT));
            if ($page instanceof Refusal) {
                throw new \LogicException('The ledger refused a cursor of its own list of payments.');
            }
            $kept = array_values(array_filter($page->items, static fn (Payment $payment): bool => $payment->created_at <= $query->at));
            $summaries = $this->reader->paymentSummaries(array_map(static fn (Payment $payment): string => $payment->public_id, $kept));
            foreach ($kept as $payment) {
                $summary = $summaries[$payment->public_id] ?? null;
                if ($summary === null) {
                    continue;
                }
                $rows[] = new ReportRowValues($summary->payer->publicId(), [
                    'reference' => LedgerReferences::of($payment->public_id),
                    'payer' => $summary->payer->display_name,
                    'payerLegalName' => $this->legalNames->keptFor($payment, $summary->payer),
                    'method' => $payment->method->value,
                    'receivedOn' => $payment->received_on,
                    'amount' => new Money($payment->amount, $payment->currency),
                    'refunded' => new Money($summary->refunded, $payment->currency),
                    'note' => $payment->note,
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
