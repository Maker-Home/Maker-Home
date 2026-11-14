<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Imports\ImportLinkKind;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Integrations\ImportKind;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Ledger\Payment;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Imports\ImportedInvoice;
use App\Support\Imports\ImportedMoneyFigures;
use App\Support\Imports\ImportedPayment;
use App\Support\Imports\ImportRowProblem;
use App\Support\Imports\ImportTally;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Database\ConnectionInterface;

/**
 * Places a source's invoices and payments (docs/design.md MIG-2, MIG-3, MIG-22, MIG-23, D179), writing
 * only through the ledger's silent writer, as the import, each record in a transaction of its own: what
 * it brings is marked as the import's, announces nothing, runs no handler of a paid line, sends nothing and
 * moves no date.
 *
 * An invoice is the ledger's under the import's own key for it, made of the source and the source's id
 * (`import:<source>:invoice:<id>`), and a payment under the same reference for a payment; so a second run
 * finds what it brought, and the ledger itself answers a second write of one with the first. Its payer
 * is the person the source's person is linked to; a record whose person is not placed is listed, and is
 * brought by a later run once they are. Invoices are placed first, so a payment can pay the lines of one
 * brought in the same run: a payment pays, in order, every line above nothing of the invoices it names,
 * and what is left is a credit to the payer, as the ledger keeps it. One that names an invoice not brought
 * is listed until it is.
 *
 * A ledger row is never changed. A record brought before that the source gives as it was is left
 * unchanged; one the source has changed since is left as it was brought and refused, with words that say
 * so, for an admin to correct here by hand. What the source gives of a payment beyond the ledger's own
 * facts, the payment company's id for it and the card's last four digits, is kept beside it
 * ({@see ImportedPaymentDetails}) and is brought up to date by a later run. A record that holds more of a
 * card than its last four digits is refused whole: nothing of it is written, and its line carries none of
 * its text, nor its id where the id is what holds it.
 */
final readonly class MoneyImport
{
    /** The reference a line names in place of a source's id that holds what could be a card's number. */
    public const string WITHHELD_REFERENCE = 'withheld';

    /** How many keys one query looks for at a time. */
    private const int CHUNK = 1000;

    /**
     * @param  ConnectionInterface  $database  Each record's transaction.
     * @param  Ledger  $ledger  The ledger's writer, whose silent writer it uses.
     * @param  LedgerReader  $reader  The ledger's figures, and the organization's currency.
     * @param  ImportLinks  $links  The person each record names.
     * @param  ImportedPaymentDetails  $details  What the source gives of a payment beyond the ledger's facts.
     * @param  MembershipDays  $days  The moment of the day an invoice was raised at its source.
     */
    public function __construct(
        private ConnectionInterface $database,
        private Ledger $ledger,
        private LedgerReader $reader,
        private ImportLinks $links,
        private ImportedPaymentDetails $details,
        private MembershipDays $days,
    ) {}

    /**
     * The import's key for an invoice of a source: the ledger's origin key of the invoice it brings.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  string  $outsideId  The source's id for the invoice.
     */
    public static function invoiceKey(int $providerId, string $outsideId): string
    {
        return "import:{$providerId}:invoice:{$outsideId}";
    }

    /**
     * The import's reference for a payment of a source: the ledger's reference of the payment it brings.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  string  $outsideId  The source's id for the payment.
     */
    public static function paymentKey(int $providerId, string $outsideId): string
    {
        return "import:{$providerId}:payment:{$outsideId}";
    }

    /**
     * Place every invoice a run read, then every payment, and answer what the comparison needs.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ?list<ImportedRecord>  $invoices  The invoices read, in the source's order; null when the source reads none.
     * @param  ?list<ImportedRecord>  $payments  The payments read, in the source's order; null when the source reads none.
     * @param  ImportTally  $tally  What the run has done.
     */
    public function placeAll(int $providerId, ?array $invoices, ?array $payments, ImportTally $tally): ImportedMoneyFigures
    {
        $figures = new ImportedMoneyFigures($invoices !== null, $payments !== null);
        $currency = $this->reader->currency();
        foreach ($invoices ?? [] as $record) {
            $this->placeInvoice($providerId, $record, $currency, $tally, $figures);
        }
        foreach ($payments ?? [] as $record) {
            $this->placePayment($providerId, $record, $currency, $tally, $figures);
        }

        return $figures;
    }

    /**
     * The comparison's lines of money: how many invoices and payments the source gave against how many of
     * them are brought here, and for a whole run how many brought here the source no longer gives, what
     * the invoices come to, what is owed of them and what the payments come to, on both sides (MIG-3). A
     * refresh of one person counts by kind alone, since its totals would be that person's account (SEC-10).
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ImportedMoneyFigures  $figures  What the run read.
     * @param  bool  $wholeRun  Whether the run read the whole source, not one person.
     * @return list<array{measure: string, source: int, here: int}>
     */
    public function comparisonRows(int $providerId, ImportedMoneyFigures $figures, bool $wholeRun): array
    {
        $rows = [];
        if ($figures->readsInvoices) {
            $read = array_values(array_unique($figures->invoices));
            $brought = $this->broughtInvoices($providerId, $read);
            $rows[] = ['measure' => 'invoices', 'source' => count($read), 'here' => count($brought)];
            if ($wholeRun) {
                $all = Invoice::query()->where('origin_key', 'like', self::invoiceKey($providerId, '').'%')->count();
                $rows[] = ['measure' => 'invoices here that the source no longer gives', 'source' => 0, 'here' => $all - count($brought)];
                [$invoiced, $owed] = $this->invoiceTotals($brought);
                $rows[] = ['measure' => 'invoiced total', 'source' => $figures->invoiced, 'here' => $invoiced];
                $rows[] = ['measure' => 'owed total', 'source' => $figures->owed, 'here' => $owed];
            }
        }
        if ($figures->readsPayments) {
            $read = array_values(array_unique($figures->payments));
            $brought = $this->broughtPayments($providerId, $read);
            $rows[] = ['measure' => 'payments', 'source' => count($read), 'here' => count($brought)];
            if ($wholeRun) {
                $all = Payment::query()->where('reference', 'like', self::paymentKey($providerId, '').'%')->count();
                $rows[] = ['measure' => 'payments here that the source no longer gives', 'source' => 0, 'here' => $all - count($brought)];
                $rows[] = ['measure' => 'paid total', 'source' => $figures->paid, 'here' => array_sum(array_map(static fn (Payment $payment): int => $payment->amount, $brought))];
            }
        }

        return $rows;
    }

    /**
     * Place one record of invoices.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ImportedRecord  $record  The record.
     * @param  string  $currency  The organization's currency.
     * @param  ImportTally  $tally  What the run has done.
     * @param  ImportedMoneyFigures  $figures  What the run read; added to.
     */
    private function placeInvoice(int $providerId, ImportedRecord $record, string $currency, ImportTally $tally, ImportedMoneyFigures $figures): void
    {
        $kind = ImportKind::Invoices->value;
        $key = self::invoiceKey($providerId, $record->outsideId);
        $imported = ImportedInvoice::from($record, $currency, $key);
        $reference = self::referenceOf($record);
        $tally->read(ImportKind::Invoices, $reference);
        $figures->invoices[] = $reference;
        if ($imported instanceof ImportRowProblem) {
            self::list($tally, $kind, $reference, $imported);

            return;
        }
        $figures->invoiced += $imported->total();
        $figures->owed += $imported->owedAtSource();
        $payer = $this->payerOf($providerId, $imported->personReference);
        if ($payer === null) {
            $tally->unplaced($kind, $reference, 'The person who pays it is not placed.');

            return;
        }
        $existing = Invoice::query()->where('origin_key', $key)->first();
        if ($existing !== null) {
            if ($this->invoiceFacts($existing) === self::sourceInvoiceFacts($payer, $imported)) {
                $tally->count(ImportOutcome::Unchanged);
            } else {
                $tally->refused($kind, $reference, 'The source changed it after it was brought. A row of the ledger is never changed, so it is left as it was brought: correct it here by hand.');
            }

            return;
        }
        $raisedAt = $imported->raisedOn === null ? null : $this->days->momentOf($imported->raisedOn);
        $brought = $this->database->transaction(fn (): Invoice|Refusal => $this->ledger->bringInvoice(new NewInvoice($payer, $imported->kind, $imported->lines, $imported->dueOn, originKey: $key, raisedAt: $raisedAt)));
        if ($brought instanceof Refusal) {
            $tally->refused($kind, $reference, $brought->message);

            return;
        }
        $tally->count(ImportOutcome::Made);
    }

    /**
     * Place one record of payments.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  ImportedRecord  $record  The record.
     * @param  string  $currency  The organization's currency.
     * @param  ImportTally  $tally  What the run has done.
     * @param  ImportedMoneyFigures  $figures  What the run read; added to.
     */
    private function placePayment(int $providerId, ImportedRecord $record, string $currency, ImportTally $tally, ImportedMoneyFigures $figures): void
    {
        $kind = ImportKind::Payments->value;
        $imported = ImportedPayment::from($record, $currency);
        $reference = self::referenceOf($record);
        $tally->read(ImportKind::Payments, $reference);
        $figures->payments[] = $reference;
        if ($imported instanceof ImportRowProblem) {
            self::list($tally, $kind, $reference, $imported);

            return;
        }
        $figures->paid += $imported->amount;
        $payer = $this->payerOf($providerId, $imported->personReference);
        if ($payer === null) {
            $tally->unplaced($kind, $reference, 'The person who paid is not placed.');

            return;
        }
        $key = self::paymentKey($providerId, $record->outsideId);
        $existing = $this->reader->paymentByReference($key);
        if ($existing !== null) {
            if ($existing->payer_person_id !== $payer->id || $existing->amount !== $imported->amount || $existing->currency !== $imported->currency || $existing->received_on !== $imported->receivedOn || $existing->method !== $imported->method) {
                $tally->refused($kind, $reference, 'The source changed it after it was brought. A row of the ledger is never changed, so it is left as it was brought: correct it here by hand.');

                return;
            }
            $kept = $this->database->transaction(fn (): bool => $this->details->keep($existing, $imported->companyReference, $imported->cardLastDigits));
            $tally->count($kept ? ImportOutcome::Changed : ImportOutcome::Unchanged);

            return;
        }
        $lines = [];
        foreach ($imported->invoiceReferences as $invoiceReference) {
            $invoice = Invoice::query()->where('origin_key', self::invoiceKey($providerId, $invoiceReference))->first();
            if ($invoice === null || ! $invoice->brought_by_import) {
                $tally->unplaced($kind, $reference, "It pays an invoice that is not brought here, {$invoiceReference}.");

                return;
            }
            if ($invoice->payer_person_id !== $payer->id) {
                $tally->unplaced($kind, $reference, "It pays an invoice of someone else here, {$invoiceReference}.");

                return;
            }
            foreach ($this->reader->linesOf($invoice) as $line) {
                if ($line->amount > 0) {
                    $lines[] = $line;
                }
            }
        }
        $payment = new NewPayment($payer, new Money($imported->amount, $imported->currency), $imported->method, $key, $imported->receivedOn, $lines, note: $imported->note);
        $brought = $this->database->transaction(function () use ($payment, $imported): Payment|Refusal {
            $brought = $this->ledger->bringPayment($payment);
            if ($brought instanceof Payment) {
                $this->details->keep($brought, $imported->companyReference, $imported->cardLastDigits);
            }

            return $brought;
        });
        if ($brought instanceof Refusal) {
            $tally->refused($kind, $reference, $brought->message);

            return;
        }
        $tally->count(ImportOutcome::Made);
    }

    /**
     * List a record that cannot be brought: refused where a rule here refuses it, else not placed.
     *
     * @param  ImportTally  $tally  What the run has done.
     * @param  string  $kind  Its kind at the source.
     * @param  string  $reference  The source's id for it, or {@see WITHHELD_REFERENCE}.
     * @param  ImportRowProblem  $problem  Why.
     */
    private static function list(ImportTally $tally, string $kind, string $reference, ImportRowProblem $problem): void
    {
        if ($problem->refused) {
            $tally->refused($kind, $reference, $problem->reason);

            return;
        }
        $tally->unplaced($kind, $reference, $problem->reason);
    }

    /**
     * The source's id for a record as a line may name it: withheld where the id itself holds what could
     * be a card's number, which is written nowhere.
     *
     * @param  ImportedRecord  $record  The record.
     */
    private static function referenceOf(ImportedRecord $record): string
    {
        return PaymentCardDigits::otherText()->holds($record->outsideId) ? self::WITHHELD_REFERENCE : $record->outsideId;
    }

    /**
     * The person here a source's person is linked to; null when they are not placed.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  string  $personReference  The source's id for the person.
     */
    private function payerOf(int $providerId, string $personReference): ?Person
    {
        $link = $this->links->find($providerId, ImportLinkKind::Person, $personReference);

        return $link === null ? null : Person::query()->whereKey($link->localId())->first();
    }

    /**
     * What an invoice brought stands at, to set beside what the source gives now: its payer, kind, due
     * day, currency and lines with their taxes.
     *
     * @param  Invoice  $invoice  The invoice.
     * @return array<array-key, mixed>
     */
    private function invoiceFacts(Invoice $invoice): array
    {
        $lines = $this->reader->linesOf($invoice);
        $taxes = [];
        foreach (InvoiceLineTax::query()->whereIn('invoice_line_id', array_map(static fn (InvoiceLine $line): int => $line->id, $lines))->orderBy('position')->get() as $tax) {
            $taxes[$tax->invoice_line_id][] = [$tax->name, $tax->rate_millionths, $tax->amount];
        }

        return [
            $invoice->payer_person_id,
            $invoice->kind->value,
            $invoice->due_on,
            $invoice->currency,
            array_map(static fn (InvoiceLine $line): array => [$line->kind->value, $line->words, $line->amount, $line->term_starts_on, $line->term_ends_on, $taxes[$line->id] ?? []], $lines),
        ];
    }

    /**
     * What the source gives of an invoice now, in the shape of {@see invoiceFacts()}.
     *
     * @param  Person  $payer  Its payer here.
     * @param  ImportedInvoice  $imported  The invoice as the source gives it.
     * @return array<array-key, mixed>
     */
    private static function sourceInvoiceFacts(Person $payer, ImportedInvoice $imported): array
    {
        return [
            $payer->id,
            $imported->kind->value,
            $imported->dueOn,
            $imported->currency,
            array_map(static fn (PricedLine $line): array => [
                $line->item->kind->value,
                $line->item->words,
                $line->beforeTax()->amount,
                $line->item->term?->startsOn,
                $line->item->term?->endsOn,
                array_map(static fn (LineTax $tax): array => [$tax->name, $tax->rateMillionths, $tax->amount->amount], $line->taxes),
            ], $imported->lines),
        ];
    }

    /**
     * The invoices brought here from a source for some of its ids.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  list<string>  $references  The source's ids.
     * @return list<Invoice>
     */
    private function broughtInvoices(int $providerId, array $references): array
    {
        $invoices = [];
        foreach (array_chunk($references, self::CHUNK) as $chunk) {
            $keys = array_map(static fn (string $reference): string => self::invoiceKey($providerId, $reference), $chunk);
            foreach (Invoice::query()->whereIn('origin_key', $keys)->where('brought_by_import', true)->orderBy('id')->get() as $invoice) {
                $invoices[] = $invoice;
            }
        }

        return $invoices;
    }

    /**
     * The payments brought here from a source for some of its ids.
     *
     * @param  int  $providerId  The source's provider record.
     * @param  list<string>  $references  The source's ids.
     * @return list<Payment>
     */
    private function broughtPayments(int $providerId, array $references): array
    {
        $payments = [];
        foreach (array_chunk($references, self::CHUNK) as $chunk) {
            $keys = array_map(static fn (string $reference): string => self::paymentKey($providerId, $reference), $chunk);
            foreach (Payment::query()->whereIn('reference', $keys)->where('brought_by_import', true)->orderBy('id')->get() as $payment) {
                $payments[] = $payment;
            }
        }

        return $payments;
    }

    /**
     * What some invoices come to, with their taxes, and what is owed of them now, worked out from the
     * ledger's rows.
     *
     * @param  list<Invoice>  $invoices  The invoices.
     * @return array{0: int, 1: int}
     */
    private function invoiceTotals(array $invoices): array
    {
        $invoiced = 0;
        $owed = 0;
        foreach (array_chunk(array_map(static fn (Invoice $invoice): int => $invoice->id, $invoices), self::CHUNK) as $chunk) {
            $lineKeys = array_values(array_map(intval(...), InvoiceLine::query()->whereIn('invoice_id', $chunk)->pluck('id')->all()));
            foreach ($this->reader->figures($lineKeys) as $line) {
                $invoiced += $line->total;
                $owed += $line->owed();
            }
        }

        return [$invoiced, $owed];
    }
}
