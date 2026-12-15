<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\Authorizer;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Ledger\LedgerInvoiceState;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Ledger\InvoiceSummary;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Memberships\Money;
use App\Support\Search\MarkedText;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchField;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchResult;
use App\Support\Search\SearchWeight;

/**
 * Invoices, for search (docs/design.md ADM-13, ADM-14, PAY-5, SEC-10, D264): found by the id given whole
 * and by nothing else, since a name finds the person, whose page leads to their money. A document holds
 * the id alone: nothing of a person, no words of a line, no admin's reason and no figure, since what an
 * invoice comes to and what is owed are worked out from the ledger's rows when a line is drawn (P6).
 *
 * Only a caller who may list invoices asks, as the list asks. Each line is read from the ledger as the
 * list reads it, and is drawn only for a payer whose money the caller sees, as the permission
 * function says for each payer at once. A line shows the payer, what the invoice comes to, what is owed
 * and the day it was raised; an invoice voided whole is past.
 */
final readonly class InvoiceSearchSource implements SearchSource
{
    /** How a line writes a day, as the line of a session does. */
    private const string DAY = 'D j M Y';

    /**
     * @param  LedgerReader  $reader  Reads the invoices as their list does.
     * @param  PayerVisibility  $visibility  Whether the caller sees each payer.
     * @param  Authorizer  $permissions  Whether the caller may list invoices.
     * @param  MembershipDays  $days  The day an invoice was raised, in the organization's time zone.
     */
    public function __construct(
        private LedgerReader $reader,
        private PayerVisibility $visibility,
        private Authorizer $permissions,
        private MembershipDays $days,
    ) {}

    /**
     * Invoices.
     */
    #[\Override]
    public function group(): SearchGroup
    {
        return SearchGroup::Invoices;
    }

    /**
     * The permission its group asks, whose area a personal token its person narrowed must be given for the
     * group to be asked at all (API-18).
     *
     * @return list<Permission>
     */
    #[\Override]
    public function permissions(): array
    {
        return [Permission::MoneyInvoiceView];
    }

    /**
     * The id, matched whole and with no mistake forgiven.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        return new SearchCollection('invoices', [SearchField::searchedText('invoiceId', false)]);
    }

    /**
     * An invoice, whose id is all a document holds.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [(new Invoice)->getAuditRecordType()];
    }

    /**
     * The invoice itself.
     *
     * @param  ChangedRecord  $record  An invoice.
     * @return list<string>
     */
    #[\Override]
    public function listFedBy(ChangedRecord $record): array
    {
        return [$record->publicId];
    }

    /**
     * Every invoice, in the byte order of the ids.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function listIds(?string $after, int $limit): array
    {
        $query = Invoice::query()->orderByRaw('public_id collate "C"')->limit($limit);
        if ($after !== null) {
            $query->whereRaw('public_id collate "C" > ?', [$after]);
        }

        return array_values(array_map(strval(...), $query->pluck('public_id')->all()));
    }

    /**
     * Each invoice's id.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<SearchDocument>
     */
    #[\Override]
    public function getDocuments(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return array_values(array_map(
            static fn (string $id): SearchDocument => new SearchDocument($id, ['invoiceId' => $id]),
            array_map(strval(...), Invoice::query()->whereIn('public_id', $ids)->orderBy('id')->pluck('public_id')->all()),
        ));
    }

    /**
     * The id, for a caller who may list invoices.
     *
     * @param  Caller  $caller  Who asked.
     * @param  string  $words  The words.
     * @param  int  $limit  The most to ask for.
     * @param  int  $offset  The place to start from.
     */
    #[\Override]
    public function getQuery(Caller $caller, string $words, int $limit, int $offset): ?SearchQuery
    {
        if (! $this->mayList($caller)) {
            return null;
        }

        return new SearchQuery($this->collection(), $words, [new SearchWeight('invoiceId')], [], $limit, $offset);
    }

    /**
     * A line for each invoice found whose payer the caller sees: the payer, what it comes to, what is owed
     * and the day it was raised, past where it was voided whole.
     *
     * @param  Caller  $caller  Who asked.
     * @param  list<SearchHit>  $hits  The hits.
     * @return list<SearchResult>
     */
    #[\Override]
    public function listLines(Caller $caller, array $hits): array
    {
        if ($hits === [] || ! $this->mayList($caller)) {
            return [];
        }
        $summaries = $this->reader->invoiceSummaries(array_map(static fn (SearchHit $hit): string => $hit->id, $hits));
        $shown = $this->visibility->showsEach($caller, array_values(array_map(static fn (InvoiceSummary $summary): Person => $summary->payer, $summaries)));
        $lines = [];
        foreach ($hits as $hit) {
            $summary = $summaries[$hit->id] ?? null;
            if ($summary === null || ($shown[$summary->payer->public_id] ?? false) !== true) {
                continue;
            }
            $detail = LedgerAmounts::words(new Money($summary->total, $summary->currency)).', '
                .LedgerAmounts::words(new Money($summary->owed, $summary->currency)).' owed, created on '.(new \DateTimeImmutable($this->days->dayOf($summary->raisedAt)))->format(self::DAY);
            $lines[] = new SearchResult($hit->id, new MarkedText($summary->payer->display_name), new MarkedText($detail), $summary->state === LedgerInvoiceState::Void);
        }

        return $lines;
    }

    /**
     * Whether the caller may list invoices, as the list itself answers it: the permission for every record,
     * and the sight of the money and the name of every payer ({@see PayerVisibility::forEveryone()}). A caller
     * the list refuses is asked nothing, so no count of what the check drops can be read from a page.
     *
     * @param  Caller  $caller  Who asked.
     */
    private function mayList(Caller $caller): bool
    {
        return $this->permissions->checkAllRecords($caller, Permission::MoneyInvoiceView) === true
            && $this->visibility->forEveryone($caller) === true;
    }
}
