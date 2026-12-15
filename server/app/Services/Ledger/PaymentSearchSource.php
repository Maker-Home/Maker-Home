<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\Authorizer;
use App\Contracts\Search\SearchSource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\SearchGroup;
use App\Enums\Ledger\LedgerPaymentMethod;
use App\Models\Imports\ImportedPaymentDetail;
use App\Models\Ledger\Payment;
use App\Models\Payments\Charge;
use App\Models\People\Person;
use App\Support\Api\Caller;
use App\Support\Audit\ChangedRecord;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\PaymentSummary;
use App\Support\Memberships\Money;
use App\Support\Search\MarkedText;
use App\Support\Search\SearchCollection;
use App\Support\Search\SearchDocument;
use App\Support\Search\SearchField;
use App\Support\Search\SearchHit;
use App\Support\Search\SearchQuery;
use App\Support\Search\SearchResult;
use App\Support\Search\SearchWeight;
use Illuminate\Database\Eloquent\Builder;

/**
 * Payments, for search (docs/design.md ADM-13, ADM-14, PAY-5, SEC-10, D264): found by the system's own
 * reference for each and by the payment company's own id for it (the charge's it came through, or what an
 * import brought of it), and by nothing else, since a name finds the person, whose page leads to their
 * money. A document holds those two alone: nothing of a person, no admin's note, no amount, no card's
 * digits and no token.
 *
 * Only a caller who may list payments asks, as the list asks. Each line is read from the ledger as the
 * list reads it, and is drawn only for a payer whose money the caller sees, as the permission
 * function says for each payer at once. A line shows the payer, the amount, the day it was received and
 * how it was paid; a payment refunded whole is past.
 */
final readonly class PaymentSearchSource implements SearchSource
{
    /** How a line writes a day, as the line of a session does. */
    private const string DAY = 'D j M Y';

    /**
     * @param  LedgerReader  $reader  Reads the payments as their list does.
     * @param  PayerVisibility  $visibility  Whether the caller sees each payer.
     * @param  Authorizer  $permissions  Whether the caller may list payments.
     */
    public function __construct(
        private LedgerReader $reader,
        private PayerVisibility $visibility,
        private Authorizer $permissions,
    ) {}

    /**
     * Payments.
     */
    #[\Override]
    public function group(): SearchGroup
    {
        return SearchGroup::Payments;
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
        return [Permission::MoneyPaymentView];
    }

    /**
     * The two references, matched whole and with no mistake forgiven.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        return new SearchCollection('payments', [
            SearchField::searchedText('reference', false),
            SearchField::searchedText('providerReference', false),
        ]);
    }

    /**
     * A payment; and a charge and what an import brought of a payment, either of which holds the payment
     * company's own id.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [(new Payment)->getAuditRecordType(), (new Charge)->getAuditRecordType(), (new ImportedPaymentDetail)->getAuditRecordType()];
    }

    /**
     * The payment itself; the payment a charge came to; the payment an
     * import's detail is of.
     *
     * @param  ChangedRecord  $record  The record.
     * @return list<string>
     */
    #[\Override]
    public function listFedBy(ChangedRecord $record): array
    {
        return match ($record->type) {
            (new Payment)->getAuditRecordType() => [$record->publicId],
            (new Charge)->getAuditRecordType() => $this->idsOf(Payment::query()->where('reference', $record->publicId)),
            (new ImportedPaymentDetail)->getAuditRecordType() => $this->idsOf(Payment::query()->whereIn('id', ImportedPaymentDetail::query()->where('public_id', $record->publicId)->select('payment_id'))),
            default => [],
        };
    }

    /**
     * Every payment, in the byte order of the ids.
     *
     * @param  ?string  $after  The last id of the page before.
     * @param  int  $limit  The most to answer.
     * @return list<string>
     */
    #[\Override]
    public function listIds(?string $after, int $limit): array
    {
        $query = Payment::query()->orderByRaw('public_id collate "C"')->limit($limit);
        if ($after !== null) {
            $query->whereRaw('public_id collate "C" > ?', [$after]);
        }

        return array_values(array_map(strval(...), $query->pluck('public_id')->all()));
    }

    /**
     * Each payment's reference, and the payment company's own id for it where the charge it came through
     * or its import gave one.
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
        $payments = Payment::query()->whereIn('public_id', $ids)->orderBy('id')->get(['id', 'public_id', 'reference'])->all();
        $references = array_map(static fn (Payment $payment): string => $payment->reference, $payments);
        $charged = Charge::query()->whereIn('public_id', $references)->whereNotNull('provider_reference')->pluck('provider_reference', 'public_id')->all();
        $brought = ImportedPaymentDetail::query()->whereIn('payment_id', array_map(static fn (Payment $payment): int => $payment->id, $payments))->whereNotNull('provider_reference')->pluck('provider_reference', 'payment_id')->all();
        $documents = [];
        foreach ($payments as $payment) {
            $fields = ['reference' => $payment->reference];
            $providerReference = $charged[$payment->reference] ?? $brought[$payment->id] ?? null;
            if (is_string($providerReference)) {
                $fields['providerReference'] = $providerReference;
            }
            $documents[] = new SearchDocument($payment->public_id, $fields);
        }

        return $documents;
    }

    /**
     * The references, for a caller who may list payments.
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

        return new SearchQuery($this->collection(), $words, [new SearchWeight('reference'), new SearchWeight('providerReference')], [], $limit, $offset);
    }

    /**
     * A line for each payment found whose payer the caller sees: the payer, the amount, the day it was
     * received and how it was paid, past where it was refunded whole.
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
        $summaries = $this->reader->paymentSummaries(array_map(static fn (SearchHit $hit): string => $hit->id, $hits));
        $shown = $this->visibility->showsEach($caller, array_values(array_map(static fn (PaymentSummary $summary): Person => $summary->payer, $summaries)));
        $lines = [];
        foreach ($hits as $hit) {
            $summary = $summaries[$hit->id] ?? null;
            if ($summary === null || ($shown[$summary->payer->public_id] ?? false) !== true) {
                continue;
            }
            $payment = $summary->payment;
            $detail = LedgerAmounts::words(new Money($payment->amount, $payment->currency)).', received on '.(new \DateTimeImmutable($payment->received_on))->format(self::DAY).', '.self::how($payment->method);
            $lines[] = new SearchResult($hit->id, new MarkedText($summary->payer->display_name), new MarkedText($detail), $summary->refundedWhole());
        }

        return $lines;
    }

    /**
     * How a payment was paid, in words.
     *
     * @param  LedgerPaymentMethod  $method  How.
     */
    private static function how(LedgerPaymentMethod $method): string
    {
        return match ($method) {
            LedgerPaymentMethod::Plugin => 'paid online',
            LedgerPaymentMethod::Cash => 'in cash',
            LedgerPaymentMethod::Check => 'by check',
            LedgerPaymentMethod::Transfer => 'by bank transfer',
        };
    }

    /**
     * The ids of the payments a query keeps.
     *
     * @param  Builder<Payment>  $payments  The query.
     * @return list<string>
     */
    private function idsOf(Builder $payments): array
    {
        return array_values(array_map(strval(...), $payments->pluck('public_id')->all()));
    }

    /**
     * Whether the caller may list payments, as the list itself answers it: the permission for every record,
     * and the sight of the money and the name of every payer ({@see PayerVisibility::forEveryone()}). A caller
     * the list refuses is asked nothing, so no count of what the check drops can be read from a page.
     *
     * @param  Caller  $caller  Who asked.
     */
    private function mayList(Caller $caller): bool
    {
        return $this->permissions->checkAllRecords($caller, Permission::MoneyPaymentView) === true
            && $this->visibility->forEveryone($caller) === true;
    }
}
