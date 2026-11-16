<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\Capabilities\SearchAsk;
use App\Contracts\Capabilities\SearchCollection;
use App\Contracts\Capabilities\SearchDocument;
use App\Contracts\Capabilities\SearchField;
use App\Contracts\Capabilities\SearchHit;
use App\Contracts\Capabilities\SearchWeight;
use App\Contracts\PermissionAnswer;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Ledger\InvoiceLineKind;
use App\Enums\Ledger\LedgerInvoiceState;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Memberships\Membership;
use App\Models\People\Household;
use App\Models\People\Person;
use App\Services\Memberships\MembershipDays;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Ledger\InvoiceSummary;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\PresentPayer;
use App\Support\Memberships\Money;
use App\Support\Search\MarkedText;
use App\Support\Search\SearchLine;
use Illuminate\Database\Eloquent\Builder;

/**
 * Invoices, for search (docs/design.md ADM-13, ADM-14, PAY-5, SEC-10): found by the id whole, by what
 * their lines say and by the name of who pays each now. A document holds those three and nothing else: no
 * admin's reason, no figure, since what an invoice comes to and what is owed are worked out from the
 * ledger's rows when a line is drawn (P6), and of its payer only the name. It follows its payer: a change
 * of the payer's name, a merge that moves the invoice, or a household's new payer writes it again.
 *
 * Only a caller who may list invoices asks, as the list asks. Each line is read from the ledger as the
 * list reads it, and is drawn only for a payer whose name and money the caller sees, as the permission
 * function says for each payer at once. A line shows the payer, what the invoice comes to, what is owed
 * and the day it was raised; an invoice voided whole is past.
 */
final readonly class InvoiceSearchSource implements SearchSource
{
    /** The kinds of line that are for a membership, whose household's payer pays them now ({@see PresentPayer}). */
    private const array MEMBERSHIP_KINDS = [InvoiceLineKind::MembershipTerm, InvoiceLineKind::PlanChangeCredit, InvoiceLineKind::PlanChangeCharge];

    /**
     * @param  LedgerReader  $reader  Reads the invoices as their list does.
     * @param  PayerSight  $sight  Whether the caller sees each payer.
     * @param  PermissionAnswer  $permissions  Whether the caller may list invoices.
     * @param  MembershipDays  $days  The day an invoice was raised, in the organization's time zone.
     */
    public function __construct(
        private LedgerReader $reader,
        private PayerSight $sight,
        private PermissionAnswer $permissions,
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
     * The id, matched whole and with no mistake forgiven, what the lines say, and the payer's name.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        return new SearchCollection('invoices', [
            SearchField::searchedText('invoiceId', false),
            SearchField::searchedText('lines'),
            SearchField::searchedText('payer'),
        ]);
    }

    /**
     * An invoice and its lines; a person, whose name a document copies; and a household and a
     * membership, which say who pays a household's invoice now.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [(new Invoice)->auditRecordKind(), (new InvoiceLine)->auditRecordKind(), (new Person)->auditRecordKind(), (new Household)->auditRecordKind(), (new Membership)->auditRecordKind()];
    }

    /**
     * The invoice itself; a line's invoice; every invoice a person was raised for or pays as a
     * household's payer; every invoice of a household's memberships; and every invoice of a membership.
     *
     * @param  ChangedRecord  $record  The record.
     * @return list<string>
     */
    #[\Override]
    public function fedBy(ChangedRecord $record): array
    {
        $person = Person::query()->where('public_id', $record->publicId)->select('id');

        return match ($record->kind) {
            (new Invoice)->auditRecordKind() => [$record->publicId],
            (new InvoiceLine)->auditRecordKind() => $this->idsOf(Invoice::query()->whereIn('id', InvoiceLine::query()->where('public_id', $record->publicId)->select('invoice_id'))),
            (new Person)->auditRecordKind() => array_values(array_unique([
                ...$this->idsOf(Invoice::query()->whereIn('payer_person_id', $person)),
                ...$this->ofMemberships(Membership::query()->whereIn('household_id', Household::query()->whereIn('payer_person_id', $person)->select('id'))),
            ])),
            (new Household)->auditRecordKind() => $this->ofMemberships(Membership::query()->whereIn('household_id', Household::query()->where('public_id', $record->publicId)->select('id'))),
            (new Membership)->auditRecordKind() => $this->ofMemberships(Membership::query()->where('public_id', $record->publicId)),
            default => [],
        };
    }

    /**
     * Every invoice, in the byte order of the ids.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function ids(?string $after, int $limit): array
    {
        $query = Invoice::query()->orderByRaw('public_id collate "C"')->limit($limit);
        if ($after !== null) {
            $query->whereRaw('public_id collate "C" > ?', [$after]);
        }

        return array_values(array_map(strval(...), $query->pluck('public_id')->all()));
    }

    /**
     * Each invoice's id, what its lines say in their order, and the name of who pays it now.
     *
     * @param  list<string>  $ids  The ids.
     * @return list<SearchDocument>
     */
    #[\Override]
    public function documents(array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        $invoices = Invoice::query()->whereIn('public_id', $ids)->select(['id', 'public_id'])->selectRaw(PresentPayer::ofInvoice().' as present_payer')->orderBy('id')->get()->all();
        $words = [];
        foreach (InvoiceLine::query()->whereIn('invoice_id', array_map(static fn (Invoice $invoice): int => $invoice->id, $invoices))->orderBy('position')->get(['invoice_id', 'words']) as $line) {
            $words[$line->invoice_id][] = $line->words;
        }
        $names = Person::query()->whereIn('id', array_map(static fn (Invoice $invoice): int => (int) $invoice->getAttribute('present_payer'), $invoices))->pluck('name', 'id')->all();
        $documents = [];
        foreach ($invoices as $invoice) {
            $fields = ['invoiceId' => $invoice->public_id, 'lines' => implode("\n", $words[$invoice->id] ?? [])];
            $name = $names[(int) $invoice->getAttribute('present_payer')] ?? null;
            if (is_string($name)) {
                $fields['payer'] = $name;
            }
            $documents[] = new SearchDocument($invoice->public_id, $fields);
        }

        return $documents;
    }

    /**
     * The id, the lines and the payer's name, for a caller who may list invoices.
     *
     * @param  Caller  $caller  Who asked.
     * @param  string  $words  The words.
     * @param  int  $limit  The most to ask for.
     * @param  int  $offset  The place to start from.
     */
    #[\Override]
    public function ask(Caller $caller, string $words, int $limit, int $offset): ?SearchAsk
    {
        if (! $this->mayList($caller)) {
            return null;
        }

        return new SearchAsk($this->collection(), $words, [new SearchWeight('invoiceId', 3), new SearchWeight('payer', 2), new SearchWeight('lines')], [], $limit, $offset);
    }

    /**
     * A line for each invoice found whose payer the caller sees: the payer, what it comes to, what is owed
     * and the day it was raised, past where it was voided whole.
     *
     * @param  Caller  $caller  Who asked.
     * @param  list<SearchHit>  $hits  The hits.
     * @return list<SearchLine>
     */
    #[\Override]
    public function lines(Caller $caller, array $hits): array
    {
        if ($hits === [] || ! $this->mayList($caller)) {
            return [];
        }
        $summaries = $this->reader->invoiceSummaries(array_map(static fn (SearchHit $hit): string => $hit->id, $hits));
        $shown = $this->sight->showsEach($caller, array_values(array_map(static fn (InvoiceSummary $summary): Person => $summary->payer, $summaries)));
        $lines = [];
        foreach ($hits as $hit) {
            $summary = $summaries[$hit->id] ?? null;
            if ($summary === null || ($shown[$summary->payer->public_id] ?? false) !== true) {
                continue;
            }
            $detail = LedgerAmounts::words(new Money($summary->total, $summary->currency)).', '
                .LedgerAmounts::words(new Money($summary->owed, $summary->currency)).' owed, raised on '.$this->days->dayOf($summary->raisedAt);
            $lines[] = new SearchLine($hit->id, MarkedText::marking($summary->payer->name, $hit->matched['payer'] ?? []), new MarkedText($detail), $summary->state === LedgerInvoiceState::Void);
        }

        return $lines;
    }

    /**
     * The ids of the invoices a query keeps.
     *
     * @param  Builder<Invoice>  $invoices  The query.
     * @return list<string>
     */
    private function idsOf(Builder $invoices): array
    {
        return array_values(array_map(strval(...), $invoices->pluck('public_id')->all()));
    }

    /**
     * The ids of the invoices that hold a line for one of some memberships, which a household's payer
     * pays now.
     *
     * @param  Builder<Membership>  $memberships  The memberships.
     * @return list<string>
     */
    private function ofMemberships(Builder $memberships): array
    {
        $kinds = array_map(static fn (InvoiceLineKind $kind): string => $kind->value, self::MEMBERSHIP_KINDS);

        return $this->idsOf(Invoice::query()->whereIn('id', InvoiceLine::query()->whereIn('kind', $kinds)->whereIn('for_record', $memberships->select('public_id'))->select('invoice_id')));
    }

    /**
     * Whether the caller may list invoices.
     *
     * @param  Caller  $caller  Who asked.
     */
    private function mayList(Caller $caller): bool
    {
        return $this->permissions->holdsForEveryRecord($caller, Permission::MoneyInvoiceList) === true;
    }
}
