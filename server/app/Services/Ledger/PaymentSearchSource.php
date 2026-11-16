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
use App\Support\Search\SearchLine;
use Illuminate\Database\Eloquent\Builder;

/**
 * Payments, for search (docs/design.md ADM-13, ADM-14, PAY-5, SEC-10): found by the system's own
 * reference for each, by the payment company's own id for it (the charge's it came through, or what an
 * import brought of it), and by the name of who paid. A document holds those three and nothing else: no
 * admin's note, no amount, no card's digits and no token, and of the payer only the name. It follows its payer: a change of the payer's name, or a
 * merge that moves the payment, writes it again.
 *
 * Only a caller who may list payments asks, as the list asks. Each line is read from the ledger as the
 * list reads it, and is drawn only for a payer whose name and money the caller sees, as the permission
 * function says for each payer at once. A line shows the payer, the amount, the day it was received and
 * how it was paid; a payment refunded whole is past.
 */
final readonly class PaymentSearchSource implements SearchSource
{
    /**
     * @param  LedgerReader  $reader  Reads the payments as their list does.
     * @param  PayerSight  $sight  Whether the caller sees each payer.
     * @param  PermissionAnswer  $permissions  Whether the caller may list payments.
     */
    public function __construct(
        private LedgerReader $reader,
        private PayerSight $sight,
        private PermissionAnswer $permissions,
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
     * The two references, matched whole and with no mistake forgiven, and the payer's name.
     */
    #[\Override]
    public function collection(): SearchCollection
    {
        return new SearchCollection('payments', [
            SearchField::searchedText('reference', false),
            SearchField::searchedText('companyReference', false),
            SearchField::searchedText('payer'),
        ]);
    }

    /**
     * A payment; a person, whose name a document copies; and a charge and what an import brought of a
     * payment, either of which holds the payment company's own id.
     *
     * @return list<string>
     */
    #[\Override]
    public function watches(): array
    {
        return [(new Payment)->auditRecordKind(), (new Person)->auditRecordKind(), (new Charge)->auditRecordKind(), (new ImportedPaymentDetail)->auditRecordKind()];
    }

    /**
     * The payment itself; every payment a person paid; the payment a charge came to; the payment an
     * import's detail is of.
     *
     * @param  ChangedRecord  $record  The record.
     * @return list<string>
     */
    #[\Override]
    public function fedBy(ChangedRecord $record): array
    {
        return match ($record->kind) {
            (new Payment)->auditRecordKind() => [$record->publicId],
            (new Person)->auditRecordKind() => $this->idsOf(Payment::query()->whereIn('payer_person_id', Person::query()->where('public_id', $record->publicId)->select('id'))),
            (new Charge)->auditRecordKind() => $this->idsOf(Payment::query()->where('reference', $record->publicId)),
            (new ImportedPaymentDetail)->auditRecordKind() => $this->idsOf(Payment::query()->whereIn('id', ImportedPaymentDetail::query()->where('public_id', $record->publicId)->select('payment_id'))),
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
    public function ids(?string $after, int $limit): array
    {
        $query = Payment::query()->orderByRaw('public_id collate "C"')->limit($limit);
        if ($after !== null) {
            $query->whereRaw('public_id collate "C" > ?', [$after]);
        }

        return array_values(array_map(strval(...), $query->pluck('public_id')->all()));
    }

    /**
     * Each payment's reference, the payment company's own id for it where the charge it came through or
     * its import gave one, and the payer's name.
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
        $payments = Payment::query()->whereIn('public_id', $ids)->orderBy('id')->get(['id', 'public_id', 'reference', 'payer_person_id'])->all();
        $references = array_map(static fn (Payment $payment): string => $payment->reference, $payments);
        $charged = Charge::query()->whereIn('public_id', $references)->whereNotNull('company_reference')->pluck('company_reference', 'public_id')->all();
        $brought = ImportedPaymentDetail::query()->whereIn('payment_id', array_map(static fn (Payment $payment): int => $payment->id, $payments))->whereNotNull('company_reference')->pluck('company_reference', 'payment_id')->all();
        $names = Person::query()->whereIn('id', array_map(static fn (Payment $payment): int => $payment->payer_person_id, $payments))->pluck('name', 'id')->all();
        $documents = [];
        foreach ($payments as $payment) {
            $fields = ['reference' => $payment->reference];
            $companyReference = $charged[$payment->reference] ?? $brought[$payment->id] ?? null;
            if (is_string($companyReference)) {
                $fields['companyReference'] = $companyReference;
            }
            $name = $names[$payment->payer_person_id] ?? null;
            if (is_string($name)) {
                $fields['payer'] = $name;
            }
            $documents[] = new SearchDocument($payment->public_id, $fields);
        }

        return $documents;
    }

    /**
     * The references and the payer's name, for a caller who may list payments.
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

        return new SearchAsk($this->collection(), $words, [new SearchWeight('reference', 3), new SearchWeight('companyReference', 3), new SearchWeight('payer', 2)], [], $limit, $offset);
    }

    /**
     * A line for each payment found whose payer the caller sees: the payer, the amount, the day it was
     * received and how it was paid, past where it was refunded whole.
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
        $summaries = $this->reader->paymentSummaries(array_map(static fn (SearchHit $hit): string => $hit->id, $hits));
        $shown = $this->sight->showsEach($caller, array_values(array_map(static fn (PaymentSummary $summary): Person => $summary->payer, $summaries)));
        $lines = [];
        foreach ($hits as $hit) {
            $summary = $summaries[$hit->id] ?? null;
            if ($summary === null || ($shown[$summary->payer->public_id] ?? false) !== true) {
                continue;
            }
            $payment = $summary->payment;
            $detail = LedgerAmounts::words(new Money($payment->amount, $payment->currency)).', received on '.$payment->received_on.', '.self::how($payment->method);
            $lines[] = new SearchLine($hit->id, MarkedText::marking($summary->payer->name, $hit->matched['payer'] ?? []), new MarkedText($detail), $summary->refundedWhole());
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
     * Whether the caller may list payments.
     *
     * @param  Caller  $caller  Who asked.
     */
    private function mayList(Caller $caller): bool
    {
        return $this->permissions->holdsForEveryRecord($caller, Permission::MoneyPaymentList) === true;
    }
}
