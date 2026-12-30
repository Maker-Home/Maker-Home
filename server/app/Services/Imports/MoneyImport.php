<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Imports\ImportStepPlace;
use App\Enums\Integrations\ImportType;
use App\Enums\Integrations\PluginReferenceType;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Ledger\Payment;
use App\Models\Ledger\PaymentVoid;
use App\Models\Ledger\Refund;
use App\Models\People\Person;
use App\Services\Ledger\Ledger;
use App\Services\Ledger\LedgerReader;
use App\Services\Memberships\MembershipDays;
use App\Support\Imports\ImportedInvoice;
use App\Support\Imports\ImportedMoneyFigures;
use App\Support\Imports\ImportedPayment;
use App\Support\Imports\ImportFields;
use App\Support\Imports\ImportOutlines;
use App\Support\Imports\ImportRowProblem;
use App\Support\Imports\ImportTally;
use App\Support\Imports\LineDetails;
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Ledger\LedgerAmounts;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Database\Eloquent\Builder;

/**
 * Places a source's invoices, payments and refunds through the ledger's silent writer, as the import, each record in a transaction of its own (MIG-2, MIG-3, MIG-22, MIG-23).
 *
 * What it brings is marked as the import's, announces nothing, runs no handler of a paid line, sends
 * nothing and moves no date. Each invoice, payment and refund share is written under an import key made of
 * the source plugin's public id and the source's ids (`import:<plugin>:invoice:<id>`,
 * `import:<plugin>:refund:<id>:payment:<id>`), so a second run finds what it brought and the ledger answers
 * a second write with the first; a refund the source split over two payments is brought once on each. A
 * payer's records are placed together, invoices first, so a payment pays the lines of an invoice brought in
 * the same run, each up to what the source allocated, the rest a credit to the payer; a record whose payer
 * or invoice is not placed is listed and waits, and a donation's payment is counted on a line of its own
 * and never waits. A ledger row is never changed: a record the source has changed since it was brought, an
 * allocation included, is left and refused with words that say so, and an invoice voided or gone at the
 * source after it was brought has what is still owed of it voided here, and a payment gone a void of its
 * own, each a new row (P7), unless a payment, refund or dispute taken here holds it, which is listed. A payment whose payment company's id
 * another brought payment carries is refused, naming the other. A record that holds more of a card than its
 * last four digits in any field is refused whole, its text and, where the id holds it, its id written
 * nowhere, while its amount still counts towards the source's totals. A dry run places each payer's records
 * in a savepoint rolled back at once, so the ledger's lock on a payer is never held until the run ends. For
 * a whole run of a source that gives outlines the source's figures come from the outlines, a voided invoice
 * is handled from its outline, and a document that waits for a full read is counted as still to bring;
 * an incremental run's outlines are not whole, so it ends nothing as gone and measures nothing (MIG-6).
 */
final readonly class MoneyImport
{
    /** The reference a line names in place of a source's id that holds what could be a card's number. */
    public const string WITHHELD_REFERENCE = 'withheld';

    /** What a line is for while its payer is not placed: such a line is never written. */
    private const string NO_PAYER = 'unplaced';

    /** How many keys one query looks for at a time. */
    private const int CHUNK = 1000;

    /** The comparison's line of the invoices that wait for a full read by a later run. */
    public const string INVOICES_TO_BRING = 'invoices still to bring';

    /** The comparison's line of the payments that wait for a full read by a later run. */
    public const string PAYMENTS_TO_BRING = 'payments still to bring';

    /** The comparison's line of the payments of donations, which are not brought yet. */
    public const string DONATIONS = 'payments of donations, not brought yet';

    /** The comparison's line of the payments the source says it refunded, in part or whole. */
    public const string REFUNDED = 'payments the source refunded in part or whole';

    /** The comparison's line of what the source says it refunded of them. */
    public const string REFUNDED_TOTAL = 'refunded total';

    /** The type a line names a refund of the source by. */
    public const string REFUNDS_TYPE = 'refunds';

    /** Why a record the source voided is voided here. */
    public const string VOIDED = 'Voided in the old member system.';

    /** Why a record the source deleted is voided here. */
    public const string DELETED = 'Deleted in the old member system.';

    /** The words of a record the source changed after it was brought. */
    private const string CHANGED_SINCE = 'The source changed %s after it was imported. A row of the ledger is never changed, so it is left as it was imported.';

    /** Why an invoice whose payer is not placed is not brought. */
    private const string PAYER_NOT_PLACED = 'The person who pays this invoice is not placed.';

    /** Why a payment whose payer is not placed is not brought. */
    private const string PAID_BY_NOT_PLACED = 'The person who made this payment is not placed.';

    /** The step of a line that is information alone. */
    private const string NOTHING_TO_DO = SessionImport::NOTHING_TO_DO;

    /** The step of a line whose payer is not placed. */
    private const string LINK_THE_PERSON_FIRST = "Link the person's record here first";

    /** The step of a record the source changed since it was brought. */
    private const string FOLLOW_HERE = 'Correct it here if it should follow';

    /** The step of a line a record here settles. */
    private const string CORRECT_IT_HERE = 'Correct it here';

    /**
     * @param  ConnectionResolverInterface  $connections  Each record's transaction, and a dry run's savepoints. Its default connection is asked at each call.
     * @param  Ledger  $ledger  The ledger's writer, whose silent writer it uses.
     * @param  LedgerReader  $reader  The ledger's figures, and the organization's currency.
     * @param  ImportLinks  $links  The person each record names.
     * @param  ImportedPaymentDetails  $details  What the source gives of a payment beyond the ledger's facts.
     * @param  MembershipDays  $days  The moment of the day an invoice was raised at its source.
     * @param  ImportedDocuments  $documents  What is kept of each document read in full.
     */
    public function __construct(
        private ConnectionResolverInterface $connections,
        private Ledger $ledger,
        private LedgerReader $reader,
        private ImportLinks $links,
        private ImportedPaymentDetails $details,
        private MembershipDays $days,
        private ImportedDocuments $documents,
    ) {}

    /**
     * The import's key for an invoice of a source: the ledger's origin key of the invoice it brings.
     *
     * @param  string  $source  The public id of the source's plugin record.
     * @param  string  $externalId  The source's id for the invoice.
     */
    public static function invoiceKey(string $source, string $externalId): string
    {
        return "import:{$source}:invoice:{$externalId}";
    }

    /**
     * The import's reference for a payment of a source: the ledger's reference of the payment it brings.
     *
     * @param  string  $source  The public id of the source's plugin record.
     * @param  string  $externalId  The source's id for the payment.
     */
    public static function paymentKey(string $source, string $externalId): string
    {
        return "import:{$source}:payment:{$externalId}";
    }

    /**
     * The import's reference for what a refund of a source gave back of one payment: the ledger's reference
     * of the refund it brings, which names the refund and the payment together, so a refund the source
     * split over two payments is brought once on each.
     *
     * @param  string  $source  The public id of the source's plugin record.
     * @param  string  $refundId  The source's id for the refund.
     * @param  string  $paymentId  The source's id for the payment.
     */
    public static function refundKey(string $source, string $refundId, string $paymentId): string
    {
        return "import:{$source}:refund:{$refundId}:payment:{$paymentId}";
    }

    /**
     * The source's id for the refund in one of the import's references for a refund.
     *
     * @param  string  $key  The reference.
     * @param  string  $source  The public id of the source's plugin record.
     */
    private static function refundIdOf(string $key, string $source): string
    {
        $rest = substr($key, strlen("import:{$source}:refund:"));
        $end = strrpos($rest, ':payment:');

        return $end === false ? $rest : substr($rest, 0, $end);
    }

    /**
     * Place every record of a run, a payer's records together, and answer what the comparison needs; a
     * whole read also voids here what is gone from the source.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name, which a step done there names.
     * @param  ?list<ImportedRecord>  $invoices  The invoices read, in the source's order; null when the source reads none.
     * @param  ?list<ImportedRecord>  $payments  The payments read, in the source's order; null when the source reads none.
     * @param  ImportTally  $tally  What the run has done.
     * @param  bool  $wholeRun  Whether the run read the whole source: false for one person, and for an incremental run.
     * @param  bool  $paymentsWhole  Whether every payment was read: false for an incremental run alone.
     * @param  bool  $dryRun  Whether the run writes nothing: each payer's records are then rolled back as soon as they are placed.
     * @param  ?ImportOutlines  $outlines  The outlines a run read of a source that gives them, whose figures
     *                                     are the source's where they are whole; null where the records read are.
     *
     * @throws \LogicException When the source's plugin record is not on file.
     */
    public function placeAll(int $pluginId, string $sourceName, ?array $invoices, ?array $payments, ImportTally $tally, bool $wholeRun = true, bool $paymentsWhole = true, bool $dryRun = false, ?ImportOutlines $outlines = null): ImportedMoneyFigures
    {
        $source = self::sourceOf($pluginId);
        $fromOutlines = $outlines !== null;
        $figures = new ImportedMoneyFigures($invoices !== null, $payments !== null, $paymentsWhole || $fromOutlines, $fromOutlines);
        $currency = $this->reader->currency();
        /** @var \ArrayObject<string, string> $providerReferences */
        $providerReferences = new \ArrayObject;
        // From outlines, a voided invoice is handled from its outline alone, and the figures count only what the outlines give.
        $voided = $fromOutlines ? array_fill_keys(array_map(static fn (ImportedRecord $record): string => $record->externalId, array_filter($outlines->invoices, ImportedInvoice::voidedIn(...))), true) : [];
        $invoices = $invoices === null ? null : array_values(array_filter($invoices, static fn (ImportedRecord $record): bool => ! isset($voided[$record->externalId])));
        $outlined = $fromOutlines ? [
            ImportType::Invoices->value => array_diff_key(array_fill_keys(array_map(static fn (ImportedRecord $record): string => $record->externalId, $outlines->invoices), true), $voided),
            ImportType::Payments->value => array_fill_keys(array_map(static fn (ImportedRecord $record): string => $record->externalId, $outlines->payments), true),
        ] : [];
        /** @var \ArrayObject<string, true> $measured */
        $measured = new \ArrayObject;
        foreach ($this->byPayer($pluginId, $invoices ?? [], $payments ?? []) as [$payer, $ofInvoices, $ofPayments]) {
            $place = function () use ($pluginId, $sourceName, $source, $payer, $ofInvoices, $ofPayments, $currency, $tally, $figures, $providerReferences, $fromOutlines, $outlined, $measured): void {
                foreach ($ofInvoices as $record) {
                    $this->placeInvoice($source, $sourceName, $payer, $record, $currency, $tally, $figures, ! $fromOutlines);
                }
                foreach ($ofPayments as $record) {
                    $this->placePayment($source, $sourceName, $payer, $record, $currency, $tally, $figures, $providerReferences, ! $fromOutlines);
                }
                if (! $fromOutlines) {
                    $this->measure($source, $ofInvoices, $ofPayments, $figures);

                    return;
                }
                if ($payer !== null) {
                    $this->connections->connection()->transaction(fn (): bool => $this->keepRead($pluginId, $source, $ofInvoices, $ofPayments));
                }
                $ids = static fn (array $records, string $type): array => array_values(array_filter(array_map(static fn (ImportedRecord $record): string => $record->externalId, $records), static fn (string $id): bool => isset($outlined[$type][$id])));
                $theirInvoices = $ids($ofInvoices, ImportType::Invoices->value);
                $theirPayments = $ids($ofPayments, ImportType::Payments->value);
                foreach ($theirInvoices as $id) {
                    $measured[ImportedDocuments::key(ImportType::Invoices, $id)] = true;
                }
                foreach ($theirPayments as $id) {
                    $measured[ImportedDocuments::key(ImportType::Payments, $id)] = true;
                }
                $this->measureIds($source, $theirInvoices, $theirPayments, $figures);
            };
            if (! $dryRun) {
                $place();

                continue;
            }
            $this->connections->connection()->beginTransaction();
            try {
                $place();
            } finally {
                $this->connections->connection()->rollBack();
            }
        }
        if ($outlines !== null) {
            $read = [
                ImportType::Invoices->value => array_fill_keys(array_map(static fn (ImportedRecord $record): string => $record->externalId, $invoices ?? []), true),
                ImportType::Payments->value => array_fill_keys(array_map(static fn (ImportedRecord $record): string => $record->externalId, $payments ?? []), true),
            ];
            $this->placeOutlines($pluginId, $sourceName, $source, $outlines, $read, $tally, $figures);
        }
        if ($outlines !== null && $outlines->whole) {
            $this->measureIds(
                $source,
                array_values(array_filter(array_map(strval(...), array_keys($outlined[ImportType::Invoices->value])), static fn (string $id): bool => ! isset($measured[ImportedDocuments::key(ImportType::Invoices, $id)]))),
                array_values(array_filter(array_map(strval(...), array_keys($outlined[ImportType::Payments->value])), static fn (string $id): bool => ! isset($measured[ImportedDocuments::key(ImportType::Payments, $id)]))),
                $figures,
            );
        }
        if ($wholeRun) {
            // Only a list shown whole can say what is gone from it: the outlines always are. The payments
            // first, so a deleted invoice whose payment was deleted too is voided whole.
            $readInFull = static fn (?array $records): array => array_values(array_map(static fn (ImportedRecord $record): string => self::referenceOf($record->externalId), $records ?? []));
            if ($payments !== null && ($paymentsWhole || $fromOutlines)) {
                $figures->paymentsGone = $this->voidGone($source, ImportType::Payments, [...$figures->payments, ...($fromOutlines ? $readInFull($payments) : [])], $tally);
            }
            if ($invoices !== null) {
                $figures->invoicesGone = $this->voidGone($source, ImportType::Invoices, [...$figures->invoices, ...$figures->voidedInvoices, ...($fromOutlines ? $readInFull($invoices) : [])], $tally);
            }
        }

        return $figures;
    }

    /**
     * Handle what the outlines give that was not placed from a full read: the source's figures of every
     * document; each voided invoice that was brought, voided here; and each document that
     * waits for a full read, listed where its payer is not placed and counted as still to bring otherwise.
     * A document whose full read matched what was kept is neither: it is here as it was brought, or was
     * listed when it was read.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $sourceName  The source's name.
     * @param  string  $source  The public id of the source's plugin record.
     * @param  ImportOutlines  $outlines  The outlines.
     * @param  array<string, array<string, true>>  $read  The source's ids read in full this run, by type.
     * @param  ImportTally  $tally  What the run has done.
     * @param  ImportedMoneyFigures  $figures  Added to.
     */
    private function placeOutlines(int $pluginId, string $sourceName, string $source, ImportOutlines $outlines, array $read, ImportTally $tally, ImportedMoneyFigures $figures): void
    {
        /** @var array<string, bool> $placed */
        $placed = [];
        $payerPlaced = function (?string $reference) use ($pluginId, &$placed): bool {
            if ($reference === null) {
                return false;
            }

            return $placed[$reference] ??= $this->payerOf($pluginId, $reference) !== null;
        };
        $type = ImportType::Invoices->value;
        foreach ($outlines->invoices as $record) {
            $reference = self::referenceOf($record->externalId);
            if (ImportedInvoice::voidedIn($record)) {
                $tally->read(ImportType::Invoices, $reference);
                $figures->voidedInvoices[] = $reference;
                if (! $outlines->whole) {
                    // An incremental run ends nothing it has not read whole: an invoice voided after it was brought waits for the full run.
                    continue;
                }
                $existing = Invoice::query()->where('origin_key', self::invoiceKey($source, $record->externalId))->first();
                if ($existing === null) {
                    $tally->count(ImportOutcome::Unchanged);

                    continue;
                }
                $figures->voidedHere += $this->voidInvoice($existing, $reference, false, $tally) ? 1 : 0;

                continue;
            }
            $figures->invoices[] = $reference;
            $sourceFigures = ImportedInvoice::outlineFiguresOf($record);
            if ($sourceFigures === null) {
                $figures->invoicesLeftOut++;
            } else {
                $figures->invoiced += $sourceFigures[0];
                $figures->owed += $sourceFigures[1];
            }
            if (isset($read[$type][$record->externalId]) || ! $outlines->waits(ImportType::Invoices, $record->externalId)) {
                continue;
            }
            $payer = ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE);
            if ($payerPlaced($payer)) {
                $figures->invoicesToBring++;

                continue;
            }
            $tally->read(ImportType::Invoices, $reference);
            self::list($tally, $type, $reference, ImportRowProblem::holdsCardNumber($record) ? ImportRowProblem::cardDetails('This invoice') : new ImportRowProblem($payer === null ? 'This invoice does not name the person who pays it, so it is not brought.' : self::PAYER_NOT_PLACED), $record, $sourceName);
        }
        $type = ImportType::Payments->value;
        foreach ($outlines->payments as $record) {
            $reference = self::referenceOf($record->externalId);
            $figures->payments[] = $reference;
            $this->countSourcePayment($record, $figures);
            if (ImportedPayment::isDonation($record) || isset($read[$type][$record->externalId]) || ! $outlines->waits(ImportType::Payments, $record->externalId)) {
                continue;
            }
            $payer = ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE);
            if ($payerPlaced($payer)) {
                $figures->paymentsToBring++;

                continue;
            }
            $tally->read(ImportType::Payments, $reference);
            self::list($tally, $type, $reference, ImportRowProblem::holdsCardNumber($record) ? ImportRowProblem::cardDetails('This payment') : new ImportRowProblem($payer === null ? 'This payment does not name the person who made it, so it is not brought.' : self::PAID_BY_NOT_PLACED), $record, $sourceName);
        }
    }

    /**
     * Count what a payment, in full or as an outline, says of itself towards the source's figures: what it
     * comes to, or that no amount could be read of it; whether it is a donation's; and what was refunded of
     * it. Nothing of it is kept.
     *
     * @param  ImportedRecord  $record  The record.
     * @param  ImportedMoneyFigures  $figures  Added to.
     */
    private function countSourcePayment(ImportedRecord $record, ImportedMoneyFigures $figures): void
    {
        $amount = ImportedPayment::amountOf($record);
        if ($amount === null) {
            $figures->paymentsLeftOut++;
        } else {
            $figures->paid += $amount;
        }
        if (ImportedPayment::isDonation($record)) {
            $figures->donations++;
        }
        $refunded = ImportedPayment::refundedOf($record);
        if ($refunded !== null) {
            $figures->refunded++;
            $figures->refundedTotal += $refunded;
        }
    }

    /**
     * Keep what was read in full of one placed payer's documents: the moment the source gave each and
     * whether it is brought here. A document whose id could hold a card's number is kept nowhere.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $source  The public id of the source's plugin record.
     * @param  list<ImportedRecord>  $invoices  The payer's invoices read in full.
     * @param  list<ImportedRecord>  $payments  The payer's payments read in full.
     * @return true Always, once kept.
     */
    private function keepRead(int $pluginId, string $source, array $invoices, array $payments): bool
    {
        $keepable = static fn (array $records): array => array_values(array_filter($records, static fn (ImportedRecord $record): bool => self::referenceOf($record->externalId) !== self::WITHHELD_REFERENCE));
        $invoices = $keepable($invoices);
        $payments = $keepable($payments);
        $broughtInvoices = array_fill_keys(array_map(static fn (Invoice $invoice): string => (string) $invoice->origin_key, $this->broughtInvoices($source, array_map(static fn (ImportedRecord $record): string => $record->externalId, $invoices))), true);
        $broughtPayments = array_fill_keys(array_map(static fn (Payment $payment): string => $payment->reference, $this->broughtPayments($source, array_map(static fn (ImportedRecord $record): string => $record->externalId, $payments))), true);
        foreach ($invoices as $record) {
            $this->documents->keep($pluginId, ImportType::Invoices, $record->externalId, $record->changedAt, isset($broughtInvoices[self::invoiceKey($source, $record->externalId)]));
        }
        foreach ($payments as $record) {
            $this->documents->keep($pluginId, ImportType::Payments, $record->externalId, $record->changedAt, isset($broughtPayments[self::paymentKey($source, $record->externalId)]));
        }

        return true;
    }

    /**
     * The comparison's lines of money: how many invoices and payments the source gave against how many of
     * them are brought here, and for a whole run how many brought here that are gone from the source or
     * voided there the run did not void, what the invoices come to, what is owed of them and what the payments come to, on both
     * sides, with how many records the source's totals leave out because no amount could be read of them
     * (MIG-3). An incremental run makes no lines. A
     * whole run also counts the payments of donations, and, where every payment was read, how many the
     * source says it refunded and what that comes to, against the payments here that carry a refund an
     * import brought and what those refunds gave back;
     * from outlines, it counts how many documents of each type are still to bring, never listed one by one.
     * A refresh of one person counts by type alone, since its totals would be that person's account (SEC-10).
     *
     * @param  ImportedMoneyFigures  $figures  What the run read and what is here of it.
     * @param  bool  $wholeRun  Whether the run read the whole source, not one person.
     * @return list<array{measure: string, source: int, here: int}>
     */
    public function comparisonRows(ImportedMoneyFigures $figures, bool $wholeRun): array
    {
        $rows = [];
        if ($figures->readsInvoices) {
            $rows[] = ['measure' => 'invoices', 'source' => count(array_unique($figures->invoices)), 'here' => $figures->invoicesHere];
            if ($wholeRun && $figures->fromOutlines) {
                $rows[] = ['measure' => self::INVOICES_TO_BRING, 'source' => $figures->invoicesToBring, 'here' => 0];
            }
            if ($wholeRun) {
                $rows[] = ['measure' => 'invoices here that the source no longer gives', 'source' => 0, 'here' => $figures->invoicesGone];
                $rows[] = ['measure' => 'invoices here that the source voided', 'source' => 0, 'here' => $figures->voidedHere];
                $rows[] = ['measure' => 'invoiced total', 'source' => $figures->invoiced, 'here' => $figures->invoicedHere];
                $rows[] = ['measure' => 'owed total', 'source' => $figures->owed, 'here' => $figures->owedHere];
                if ($figures->invoicesLeftOut > 0) {
                    $rows[] = ['measure' => 'invoices the totals leave out, no amount being read of them', 'source' => $figures->invoicesLeftOut, 'here' => 0];
                }
            }
        }
        if ($figures->readsPayments) {
            $rows[] = ['measure' => 'payments', 'source' => count(array_unique($figures->payments)), 'here' => $figures->paymentsHere];
            if ($wholeRun && $figures->fromOutlines) {
                $rows[] = ['measure' => self::PAYMENTS_TO_BRING, 'source' => $figures->paymentsToBring, 'here' => 0];
            }
            if ($wholeRun) {
                $rows[] = ['measure' => self::DONATIONS, 'source' => $figures->donations, 'here' => 0];
            }
            if ($wholeRun && $figures->paymentsWhole) {
                $rows[] = ['measure' => 'payments here that the source no longer gives', 'source' => 0, 'here' => $figures->paymentsGone];
                $rows[] = ['measure' => 'paid total', 'source' => $figures->paid, 'here' => $figures->paidHere];
                $rows[] = ['measure' => self::REFUNDED, 'source' => $figures->refunded, 'here' => $figures->refundedHere];
                $rows[] = ['measure' => self::REFUNDED_TOTAL, 'source' => $figures->refundedTotal, 'here' => $figures->refundedTotalHere];
                if ($figures->paymentsLeftOut > 0) {
                    $rows[] = ['measure' => 'payments the totals leave out, no amount being read of them', 'source' => $figures->paymentsLeftOut, 'here' => 0];
                }
            }
        }

        return $rows;
    }

    /**
     * The public id of a source's plugin record, which the import's keys are made of.
     *
     * @param  int  $pluginId  The source's plugin record.
     *
     * @throws \LogicException When the record is not on file.
     */
    private static function sourceOf(int $pluginId): string
    {
        $publicId = PluginRecord::query()->whereKey($pluginId)->value('public_id');
        if (! is_string($publicId)) {
            throw new \LogicException('An import places money only for a plugin on file.');
        }

        return $publicId;
    }

    /**
     * The records read, by the person here who pays them, in the order each payer is first named: each
     * payer with their invoices and their payments, in the source's order; the records of nobody placed
     * together, under no payer.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  list<ImportedRecord>  $invoices  The invoices read.
     * @param  list<ImportedRecord>  $payments  The payments read.
     * @return list<array{0: ?Person, 1: list<ImportedRecord>, 2: list<ImportedRecord>}>
     */
    private function byPayer(int $pluginId, array $invoices, array $payments): array
    {
        $payers = [];
        $groups = [];
        foreach ([1 => $invoices, 2 => $payments] as $place => $records) {
            foreach ($records as $record) {
                $reference = ImportFields::text($record->fields, ImportFields::PERSON_REFERENCE) ?? '';
                if (! array_key_exists($reference, $payers)) {
                    $payers[$reference] = $reference === '' ? null : $this->payerOf($pluginId, $reference);
                }
                $payer = $payers[$reference];
                $group = $payer === null ? 'none' : 'payer:'.$payer->id;
                $groups[$group] ??= [$payer, [], []];
                $groups[$group][$place][] = $record;
            }
        }

        return array_values($groups);
    }

    /**
     * Place one record of invoices.
     *
     * @param  string  $source  The public id of the source's plugin record.
     * @param  string  $sourceName  The source's name.
     * @param  ?Person  $payer  The person here who pays it; null when they are not placed.
     * @param  ImportedRecord  $record  The record.
     * @param  string  $currency  The organization's currency.
     * @param  ImportTally  $tally  What the run has done.
     * @param  ImportedMoneyFigures  $figures  What the run read; added to.
     * @param  bool  $countsSource  Whether it adds to the source's figures; false where outlines give them.
     */
    private function placeInvoice(string $source, string $sourceName, ?Person $payer, ImportedRecord $record, string $currency, ImportTally $tally, ImportedMoneyFigures $figures, bool $countsSource = true): void
    {
        $type = ImportType::Invoices->value;
        $key = self::invoiceKey($source, $record->externalId);
        $reference = self::referenceOf($record->externalId);
        $tally->read(ImportType::Invoices, $reference);
        $imported = ImportedInvoice::from($record, $currency, $payer === null ? self::NO_PAYER : $payer->public_id);
        if ($imported instanceof ImportRowProblem) {
            if ($countsSource) {
                $figures->invoices[] = $reference;
                $sourceFigures = ImportedInvoice::figuresOf($record, $currency);
                if ($sourceFigures === null) {
                    $figures->invoicesLeftOut++;
                } else {
                    $figures->invoiced += $sourceFigures[0];
                    $figures->owed += $sourceFigures[1];
                }
            }
            self::list($tally, $type, $reference, $imported, $record, $sourceName);

            return;
        }
        $existing = Invoice::query()->where('origin_key', $key)->first();
        $raised = $imported->raisedOn === null ? null : $this->days->momentOf($imported->raisedOn);
        $line = static fn (string $step, ?ImportStepPlace $stepAt): LineDetails => new LineDetails($imported->number, $raised, step: $step, stepAt: $stepAt);
        if ($imported->voidedOn !== null) {
            $figures->voidedInvoices[] = $reference;
            if ($existing === null) {
                $tally->count(ImportOutcome::Unchanged);

                return;
            }
            $figures->voidedHere += $this->voidInvoice($existing, $reference, false, $tally) ? 1 : 0;

            return;
        }
        if ($countsSource) {
            $figures->invoices[] = $reference;
            $figures->invoiced += $imported->sourceTotal();
            $figures->owed += $imported->owedAtSource();
        }
        if ($payer === null) {
            $tally->unplaced($type, $reference, self::PAYER_NOT_PLACED, details: $line(self::LINK_THE_PERSON_FIRST, null));

            return;
        }
        if ($existing !== null) {
            $here = $this->getInvoiceDetails($existing);
            $there = self::getSourceInvoiceDetails($payer, $imported);
            if ($here === $there) {
                $tally->count(ImportOutcome::Unchanged);
            } else {
                $tally->refused($type, $reference, sprintf(self::CHANGED_SINCE, 'this invoice'), $payer->id, new LineDetails($imported->number, $raised, PluginReferenceType::Invoice, $existing->id, self::FOLLOW_HERE, ImportStepPlace::Here, $this->invoiceDifferences($existing, $here, $imported, $there)));
            }

            return;
        }
        $raisedAt = $imported->raisedOn === null ? null : $this->days->momentOf($imported->raisedOn);
        $brought = $this->connections->connection()->transaction(fn (): Invoice|Refusal => $this->ledger->bringInvoice(new NewInvoice($payer, $imported->type, $imported->lines, $imported->dueOn, originKey: $key, raisedAt: $raisedAt)));
        if ($brought instanceof Refusal) {
            $tally->refused($type, $reference, $brought->message, $payer->id, $line("Correct it at {$sourceName}", ImportStepPlace::Source));

            return;
        }
        $tally->count(ImportOutcome::Made);
    }

    /**
     * Place one record of payments.
     *
     * @param  string  $source  The public id of the source's plugin record.
     * @param  string  $sourceName  The source's name.
     * @param  ?Person  $payer  The person here who paid it; null when they are not placed.
     * @param  ImportedRecord  $record  The record.
     * @param  string  $currency  The organization's currency.
     * @param  ImportTally  $tally  What the run has done.
     * @param  ImportedMoneyFigures  $figures  What the run read; added to.
     * @param  \ArrayObject<string, string>  $providerReferences  The payment company's ids of the payments this run brought, each with the source's id of its payment; added to.
     * @param  bool  $countsSource  Whether it adds to the source's figures; false where outlines give them.
     */
    private function placePayment(string $source, string $sourceName, ?Person $payer, ImportedRecord $record, string $currency, ImportTally $tally, ImportedMoneyFigures $figures, \ArrayObject $providerReferences, bool $countsSource = true): void
    {
        $type = ImportType::Payments->value;
        $reference = self::referenceOf($record->externalId);
        $tally->read(ImportType::Payments, $reference);
        if ($countsSource) {
            $figures->payments[] = $reference;
            $this->countSourcePayment($record, $figures);
        }
        $imported = ImportedPayment::from($record, $currency);
        if ($imported instanceof ImportRowProblem) {
            self::list($tally, $type, $reference, $imported, $record, $sourceName);

            return;
        }
        $received = $this->days->momentOf($imported->receivedOn);
        $lineOf = static fn (string $step, ?ImportStepPlace $stepAt): LineDetails => self::paymentLine($imported->number, $received, null, $step, $stepAt);
        if ($imported->donation) {
            // Counted on a line of its own, never listed, so it never waits and never keeps a run reading everything.
            return;
        }
        if ($payer === null) {
            $tally->unplaced($type, $reference, self::PAID_BY_NOT_PLACED, details: $lineOf(self::LINK_THE_PERSON_FIRST, null));

            return;
        }
        $key = self::paymentKey($source, $record->externalId);
        $existing = $this->reader->paymentByReference($key);
        if ($existing !== null) {
            $this->compareBrought($source, $sourceName, $existing, $payer, $imported, $reference, $tally, $received);

            return;
        }
        if ($imported->providerReference !== null) {
            $prefix = self::paymentKey($source, '');
            $other = $providerReferences[$imported->providerReference] ?? self::sourceIdOf($this->details->findOtherWithProviderReference($prefix, $imported->providerReference, $key), $prefix);
            if ($other !== null) {
                $tally->refused($type, $reference, "This payment's id at the payment company is that of another payment brought from the source, {$other}. One payment may be held there under two ids.", $payer->id, $lineOf('Decide which is the one, and record the other here if it is a payment of its own', ImportStepPlace::Here));

                return;
            }
        }
        $lines = [];
        $upTo = [];
        foreach ($imported->allocations as [$invoiceReference, $allocated]) {
            $invoice = Invoice::query()->where('origin_key', self::invoiceKey($source, $invoiceReference))->first();
            if ($invoice === null || ! $invoice->brought_by_import) {
                $tally->unplaced($type, $reference, "This payment pays an invoice that is not brought here, {$invoiceReference}.", personId: $payer->id, details: $lineOf("Correct it at {$sourceName}", ImportStepPlace::Source));

                return;
            }
            if ($invoice->payer_person_id !== $payer->id) {
                $tally->unplaced($type, $reference, "This payment pays an invoice of someone else here, {$invoiceReference}.", personId: $payer->id, details: $lineOf("Correct it at {$sourceName}", ImportStepPlace::Source));

                return;
            }
            $charging = array_values(array_filter($this->reader->linesOf($invoice), static fn (InvoiceLine $line): bool => $line->amount > 0));
            $owing = $this->reader->figures(array_map(static fn (InvoiceLine $line): int => $line->id, $charging));
            $left = $allocated;
            foreach ($charging as $line) {
                $lines[] = $line;
                if ($left !== null) {
                    // What the source allocated to the invoice pays its lines in order, and nothing beyond it.
                    $part = min($left, isset($owing[$line->id]) ? $owing[$line->id]->owed() : 0);
                    $upTo[$line->id] = $part;
                    $left -= $part;
                }
            }
        }
        $payment = new NewPayment($payer, new Money($imported->amount, $imported->currency), $imported->method, $key, $imported->receivedOn, $lines, note: $imported->note, upTo: $upTo);
        $brought = $this->connections->connection()->transaction(function () use ($payment, $imported): Payment|Refusal {
            $brought = $this->ledger->bringPayment($payment);
            if ($brought instanceof Payment) {
                $this->details->keep($brought, $imported->providerReference, $imported->cardLastDigits, $imported->allocations);
            }

            return $brought;
        });
        if ($brought instanceof Refusal) {
            $tally->refused($type, $reference, $brought->message, $payer->id, $lineOf("Correct it at {$sourceName}", ImportStepPlace::Source));

            return;
        }
        if ($imported->providerReference !== null) {
            $providerReferences[$imported->providerReference] = $reference;
        }
        $this->bringRefunds($source, $sourceName, $brought, $imported, $tally);
        $tally->count(ImportOutcome::Made);
    }

    /**
     * Set a payment the source gives beside the one brought before: refused where the source has changed
     * it since, its allocations included, else unchanged, its payment company's id and card's last digits
     * brought up to date and the refunds the source gives of it brought.
     *
     * @param  string  $source  The public id of the source's plugin record.
     * @param  string  $sourceName  The source's name.
     * @param  Payment  $existing  The payment brought before.
     * @param  Person  $payer  Its payer here.
     * @param  ImportedPayment  $imported  The payment as the source gives it now.
     * @param  string  $reference  The source's id for it, as a line names it.
     * @param  ImportTally  $tally  What the run has done.
     * @param  \DateTimeImmutable  $received  The moment its day received begins.
     */
    private function compareBrought(string $source, string $sourceName, Payment $existing, Person $payer, ImportedPayment $imported, string $reference, ImportTally $tally, \DateTimeImmutable $received): void
    {
        $type = ImportType::Payments->value;
        $differences = self::paymentDifferences($existing, $payer, $imported);
        if ($differences !== []) {
            $tally->refused($type, $reference, sprintf(self::CHANGED_SINCE, 'this payment'), $payer->id, self::paymentLine($imported->number, $received, $existing, self::FOLLOW_HERE, ImportStepPlace::Here, $differences));

            return;
        }
        $broughtWith = $this->details->of($existing)?->source_allocations;
        if ($broughtWith !== null && $broughtWith !== $imported->allocations) {
            $tally->refused($type, $reference, 'The source has allocated this payment otherwise since it was imported, to other invoices or other amounts of them. A row of the ledger is never changed, so it is left as it was imported.', $payer->id, self::paymentLine($imported->number, $received, $existing, self::CORRECT_IT_HERE, ImportStepPlace::Here));

            return;
        }
        $kept = $this->connections->connection()->transaction(fn (): bool => $this->details->keep($existing, $imported->providerReference, $imported->cardLastDigits));
        $refunded = $this->bringRefunds($source, $sourceName, $existing, $imported, $tally);
        $tally->count($kept || $refunded ? ImportOutcome::Changed : ImportOutcome::Unchanged);
    }

    /**
     * Bring what each refund of the source gave back of a payment brought here, and say whether any was
     * written (MIG-2): each share not here is brought, each in a transaction of its own; one here as the
     * source gives it is left; one here of another amount, or one here gone from the source, is
     * listed by the payer and left, since a row of the ledger is never changed (P7). A refund the ledger
     * refuses, or one the source gives without its day or amount, is listed with why.
     *
     * @param  string  $source  The public id of the source's plugin record.
     * @param  string  $sourceName  The source's name.
     * @param  Payment  $payment  The payment, brought here.
     * @param  ImportedPayment  $imported  The payment as the source gives it now.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function bringRefunds(string $source, string $sourceName, Payment $payment, ImportedPayment $imported, ImportTally $tally): bool
    {
        $line = fn (string $step, ImportStepPlace $stepAt): LineDetails => self::paymentLine($imported->number, $this->days->momentOf($imported->receivedOn), $payment, $step, $stepAt);
        $prefix = self::paymentKey($source, '');
        $paymentId = substr($payment->reference, strlen($prefix));
        $given = [];
        $written = false;
        foreach ($imported->refunds as [$refundId, $amount, $givenBackOn]) {
            $key = self::refundKey($source, $refundId, $paymentId);
            $given[$key] = true;
            $existing = Refund::query()->where('reference', $key)->first();
            if ($existing !== null) {
                if ($existing->payment_id === $payment->id && $this->reader->refundTotal($existing) !== $amount) {
                    $tally->difference(self::REFUNDS_TYPE, self::referenceOf($refundId), 'The source changed what this refund gave back of a payment after it was brought. A row of the ledger is never changed, so it is left as it was imported.', $payment->payer_person_id, $line(self::CORRECT_IT_HERE, ImportStepPlace::Here));
                }

                continue;
            }
            $brought = $this->connections->connection()->transaction(fn (): Refund|Refusal => $this->ledger->bringRefund($payment, $key, $amount, $givenBackOn));
            if ($brought instanceof Refusal) {
                $tally->difference(self::REFUNDS_TYPE, self::referenceOf($refundId), 'This refund of a payment brought here is not brought: '.$brought->message, $payment->payer_person_id, $line("Correct it at {$sourceName}", ImportStepPlace::Source));

                continue;
            }
            $written = true;
        }
        foreach ($imported->refundsNotGivenWhole as $refundId) {
            $given[self::refundKey($source, $refundId, $paymentId)] = true;
            $tally->difference(self::REFUNDS_TYPE, self::referenceOf($refundId), 'The source gives no day or no amount for this refund of a payment, so it is not brought.', $payment->payer_person_id, $line('Record it here', ImportStepPlace::Here));
        }
        foreach (Refund::query()->where('payment_id', $payment->id)->where('brought_by_import', true)->orderBy('id')->get() as $here) {
            if (! isset($given[$here->reference])) {
                $tally->difference(self::REFUNDS_TYPE, self::referenceOf(self::refundIdOf($here->reference, $source)), 'The source no longer gives this refund of a payment brought here. A row of the ledger is never changed, so it is left as it was imported.', $payment->payer_person_id, $line(self::CORRECT_IT_HERE, ImportStepPlace::Here));
            }
        }

        return $written;
    }

    /**
     * Add what is here of one payer's records to the figures: how many of their invoices read that the
     * source has not voided, and of their payments read, are brought, and what those come to.
     *
     * @param  string  $source  The public id of the source's plugin record.
     * @param  list<ImportedRecord>  $invoices  The payer's invoices read.
     * @param  list<ImportedRecord>  $payments  The payer's payments read.
     * @param  ImportedMoneyFigures  $figures  Added to.
     */
    private function measure(string $source, array $invoices, array $payments, ImportedMoneyFigures $figures): void
    {
        $voided = array_fill_keys($figures->voidedInvoices, true);
        $live = array_values(array_filter(array_map(static fn (ImportedRecord $record): string => $record->externalId, $invoices), static fn (string $id): bool => ! isset($voided[self::referenceOf($id)])));
        $this->measureIds($source, $live, array_map(static fn (ImportedRecord $record): string => $record->externalId, $payments), $figures);
    }

    /**
     * Add what is here of some of the source's invoices, none of them voided, and payments to the figures:
     * how many are brought, and what those come to, with the refunds an import brought of the payments.
     *
     * @param  string  $source  The public id of the source's plugin record.
     * @param  list<string>  $invoices  The source's ids of the invoices.
     * @param  list<string>  $payments  The source's ids of the payments.
     * @param  ImportedMoneyFigures  $figures  Added to.
     */
    private function measureIds(string $source, array $invoices, array $payments, ImportedMoneyFigures $figures): void
    {
        $brought = $this->broughtInvoices($source, $invoices);
        [$invoiced, $owed] = $this->invoiceTotals($brought);
        $figures->invoicesHere += count($brought);
        $figures->invoicedHere += $invoiced;
        $figures->owedHere += $owed;
        // A voided payment pays nothing, so the money here leaves it out (PAY-5).
        $voided = array_fill_keys(array_map(intval(...), PaymentVoid::query()->pluck('payment_id')->all()), true);
        $paid = array_values(array_filter($this->broughtPayments($source, $payments), static fn (Payment $payment): bool => ! isset($voided[$payment->id])));
        $figures->paymentsHere += count($paid);
        $figures->paidHere += array_sum(array_map(static fn (Payment $payment): int => $payment->amount, $paid));
        foreach (array_chunk(array_map(static fn (Payment $payment): int => $payment->id, $paid), self::CHUNK) as $chunk) {
            $refunds = Refund::query()->whereIn('payment_id', $chunk)->where('brought_by_import', true)->orderBy('id')->get(['id', 'payment_id']);
            $figures->refundedHere += count(array_unique(array_map(static fn (Refund $refund): int => $refund->payment_id, $refunds->all())));
            $figures->refundedTotalHere += array_sum($this->reader->refundTotals(array_values(array_map(static fn (Refund $refund): int => $refund->id, $refunds->all()))));
        }
    }

    /**
     * Void here each record of a type brought from a source that a whole read did not give (MIG-3, P7): an
     * invoice as {@see voidInvoice()} voids one the source deleted; a payment through the ledger's import
     * void, after which it pays nothing, counted changed and listed by its payer. A payment with a refund
     * here the import did not bring, or one that answers a dispute, was changed here since: it is listed and
     * left. One voided already is passed over. A read that gave none of the type ends none. While the
     * migration that lets a record end so is pending, each is listed and left. It answers how many were
     * left, which the comparison counts.
     *
     * @param  string  $source  The public id of the source's plugin record.
     * @param  ImportType  $type  Invoices or payments.
     * @param  list<string>  $read  The source's ids read of the type, as lines name them.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function voidGone(string $source, ImportType $type, array $read, ImportTally $tally): int
    {
        if ($read === []) {
            // A source that gives none of a type at all ends none, as one that gives no plan ends no plan.
            return 0;
        }
        $given = array_fill_keys($read, true);
        $invoices = $type === ImportType::Invoices;
        $prefix = $invoices ? self::invoiceKey($source, '') : self::paymentKey($source, '');
        $pattern = addcslashes($prefix, '\\%_').'%';
        $left = 0;
        if ($invoices) {
            foreach (Invoice::query()->where('origin_key', 'like', $pattern)->where('brought_by_import', true)->orderBy('id')->get() as $invoice) {
                $reference = self::referenceOf(substr((string) $invoice->origin_key, strlen($prefix)));
                if (! isset($given[$reference])) {
                    $left += $this->voidInvoice($invoice, $reference, true, $tally) ? 1 : 0;
                }
            }

            return $left;
        }
        $payments = Payment::query()->where('reference', 'like', $pattern)->where('brought_by_import', true)
            ->whereNotIn('id', PaymentVoid::query()->select('payment_id'))->orderBy('id')->get();
        foreach ($payments as $payment) {
            $reference = self::referenceOf(substr($payment->reference, strlen($prefix)));
            if (isset($given[$reference])) {
                continue;
            }
            if (! $this->links->canEndGone()) {
                $left++;
                $tally->difference($type->value, $reference, sprintf(PeopleImport::UPGRADE_PENDING, 'this payment'), $payment->payer_person_id, self::paymentLine(null, $this->days->momentOf($payment->received_on), $payment, SessionImport::UNTIL_UPGRADED, null));

                continue;
            }
            $changedHere = Refund::query()->where('payment_id', $payment->id)
                ->where(static fn (Builder $refunds): Builder => $refunds->where('brought_by_import', false)->orWhereNotNull('dispute_id'))->exists();
            if ($changedHere) {
                $left++;
                $tally->count(ImportOutcome::Unchanged);
                $tally->difference($type->value, $reference, 'The source no longer gives this payment, but a refund or a dispute of it is on record here, so the import leaves it.', $payment->payer_person_id, self::paymentLine(null, $this->days->momentOf($payment->received_on), $payment, self::NOTHING_TO_DO, null));

                continue;
            }
            $voided = $this->ledger->voidBroughtPayment($payment, self::DELETED);
            if ($voided instanceof Refusal) {
                $tally->refused($type->value, $reference, $voided->message, $payment->payer_person_id, self::paymentLine(null, $this->days->momentOf($payment->received_on), $payment, self::CORRECT_IT_HERE, ImportStepPlace::Here));

                continue;
            }
            $tally->count(ImportOutcome::Changed);
            $tally->difference($type->value, $reference, 'The source no longer gives this payment, so it was voided here.', $payment->payer_person_id, self::paymentLine(null, $this->days->momentOf($payment->received_on), $payment, self::NOTHING_TO_DO, null));
        }

        return $left;
    }

    /**
     * Void what is still owed of an invoice brought here that the source voided or deleted, through the
     * ledger's import void (MIG-3, P7): a line paid stays paid, and every row stays. One of which nothing is
     * owed is passed over, counted unchanged. One a payment taken here paid part of is listed and left.
     * While the migration that lets a record end so is pending, each is listed and left.
     *
     * @param  Invoice  $invoice  The invoice, brought here.
     * @param  string  $reference  The source's id for it, as lines name it.
     * @param  bool  $deleted  Whether the source deleted it, not voided it.
     * @param  ImportTally  $tally  What the run has done.
     * @return bool Whether it was left, which the comparison counts.
     */
    private function voidInvoice(Invoice $invoice, string $reference, bool $deleted, ImportTally $tally): bool
    {
        $type = ImportType::Invoices->value;
        if ($this->invoiceTotals([$invoice])[1] <= 0) {
            $tally->count(ImportOutcome::Unchanged);

            return false;
        }
        if (! $this->links->canEndGone()) {
            $tally->difference($type, $reference, sprintf(PeopleImport::UPGRADE_PENDING, 'this invoice'), $invoice->payer_person_id, self::invoiceLine($invoice, SessionImport::UNTIL_UPGRADED, null));

            return true;
        }
        $voided = $this->ledger->voidBroughtInvoice($invoice, $deleted ? self::DELETED : self::VOIDED);
        if ($voided instanceof Refusal && $voided->code === RefusalCode::PaymentUnderWay) {
            $tally->count(ImportOutcome::Unchanged);
            $tally->difference($type, $reference, 'The source no longer gives this invoice, but a payment taken here paid part of it, so the import leaves it.', $invoice->payer_person_id, self::invoiceLine($invoice, self::NOTHING_TO_DO, null));

            return true;
        }
        if ($voided instanceof Refusal) {
            $tally->refused($type, $reference, $voided->message, $invoice->payer_person_id, self::invoiceLine($invoice, self::CORRECT_IT_HERE, ImportStepPlace::Here));

            return false;
        }
        $tally->count(ImportOutcome::Changed);
        $tally->difference($type, $reference, $deleted ? 'The source deleted this invoice, so what was still owed of it was voided here.' : 'The source voided this invoice, so what was still owed of it was voided here.', $invoice->payer_person_id, self::invoiceLine($invoice, self::NOTHING_TO_DO, null));

        return false;
    }

    /**
     * List a record that cannot be brought: refused where a rule here refuses it, else not placed.
     *
     * @param  ImportTally  $tally  What the run has done.
     * @param  string  $type  Its type at the source.
     * @param  string  $reference  The source's id for it, or {@see WITHHELD_REFERENCE}.
     * @param  ImportRowProblem  $problem  Why.
     * @param  ImportedRecord  $record  The record, whose number names it.
     * @param  string  $sourceName  The source's name, where the record is corrected.
     */
    private static function list(ImportTally $tally, string $type, string $reference, ImportRowProblem $problem, ImportedRecord $record, string $sourceName): void
    {
        $notPlaced = in_array($problem->reason, [self::PAYER_NOT_PLACED, self::PAID_BY_NOT_PLACED], true);
        $details = new LineDetails(
            name: ImportFields::text($record->fields, ImportFields::NUMBER),
            step: $notPlaced ? self::LINK_THE_PERSON_FIRST : "Correct it at {$sourceName}",
            stepAt: $notPlaced ? null : ImportStepPlace::Source,
        );
        if ($problem->refused) {
            $tally->refused($type, $reference, $problem->reason, details: $details);

            return;
        }
        $tally->unplaced($type, $reference, $problem->reason, details: $details);
    }

    /**
     * What a line about an invoice here says beside its reason: its day raised and the invoice. The source's
     * number is not kept here, so it names none.
     *
     * @param  Invoice  $invoice  The invoice.
     * @param  string  $step  What settles it.
     * @param  ?ImportStepPlace  $stepAt  Where.
     */
    private static function invoiceLine(Invoice $invoice, string $step, ?ImportStepPlace $stepAt): LineDetails
    {
        return new LineDetails(null, $invoice->raised_at->toDateTimeImmutable(), PluginReferenceType::Invoice, $invoice->id, $step, $stepAt);
    }

    /**
     * What a line about a payment says beside its reason.
     *
     * @param  ?string  $number  The source's number for it; null for none.
     * @param  ?\DateTimeImmutable  $at  The moment its day received begins; null for none.
     * @param  ?Payment  $payment  The payment here; null for none.
     * @param  string  $step  What settles it.
     * @param  ?ImportStepPlace  $stepAt  Where.
     * @param  list<array{field: string, source: ?string, here: ?string}>  $differences  The fields that differ.
     */
    private static function paymentLine(?string $number, ?\DateTimeImmutable $at, ?Payment $payment, string $step, ?ImportStepPlace $stepAt, array $differences = []): LineDetails
    {
        return new LineDetails($number, $at, $payment === null ? null : PluginReferenceType::Payment, $payment?->id, $step, $stepAt, $differences);
    }

    /**
     * How a payment brought differs from what the source gives of it now, each part only where it differs; its
     * payer named alone.
     *
     * @param  Payment  $existing  The payment here.
     * @param  Person  $payer  The payer the source names, as placed here.
     * @param  ImportedPayment  $imported  The payment as the source gives it.
     * @return list<array{field: string, source: ?string, here: ?string}>
     */
    private static function paymentDifferences(Payment $existing, Person $payer, ImportedPayment $imported): array
    {
        $differences = [];
        if ($existing->payer_person_id !== $payer->id) {
            $differences[] = ['field' => 'payer', 'source' => null, 'here' => null];
        }
        if ($existing->amount !== $imported->amount || $existing->currency !== $imported->currency) {
            $differences[] = ['field' => 'amount', 'source' => LedgerAmounts::words(new Money($imported->amount, $imported->currency)), 'here' => LedgerAmounts::words(new Money($existing->amount, $existing->currency))];
        }
        if ($existing->currency !== $imported->currency) {
            $differences[] = ['field' => 'currency', 'source' => $imported->currency, 'here' => $existing->currency];
        }
        if ($existing->received_on !== $imported->receivedOn) {
            $differences[] = ['field' => 'receivedOn', 'source' => $imported->receivedOn, 'here' => $existing->received_on];
        }
        if ($existing->method !== $imported->method) {
            $differences[] = ['field' => 'method', 'source' => $imported->method->value, 'here' => $existing->method->value];
        }

        return $differences;
    }

    /**
     * How an invoice brought differs from what the source gives of it now, in the five parts the two details
     * compare, each only where it differs: its payer named alone, its lines by how many, and its total beside them.
     *
     * @param  Invoice  $existing  The invoice here.
     * @param  array<array-key, mixed>  $here  Its details ({@see getInvoiceDetails()}).
     * @param  ImportedInvoice  $imported  The invoice as the source gives it.
     * @param  array<array-key, mixed>  $there  The source's details ({@see getSourceInvoiceDetails()}).
     * @return list<array{field: string, source: ?string, here: ?string}>
     */
    private function invoiceDifferences(Invoice $existing, array $here, ImportedInvoice $imported, array $there): array
    {
        $differences = [];
        if ($here[0] !== $there[0]) {
            $differences[] = ['field' => 'payer', 'source' => null, 'here' => null];
        }
        if ($here[1] !== $there[1]) {
            $differences[] = ['field' => 'type', 'source' => $imported->type->value, 'here' => $existing->type->value];
        }
        if ($here[2] !== $there[2]) {
            $differences[] = ['field' => 'dueOn', 'source' => $imported->dueOn, 'here' => $existing->due_on];
        }
        if ($here[3] !== $there[3]) {
            $differences[] = ['field' => 'currency', 'source' => $imported->currency, 'here' => $existing->currency];
        }
        if ($here[4] !== $there[4]) {
            $count = static fn (int $lines): string => $lines === 1 ? '1 line' : "{$lines} lines";
            $hereLines = is_array($here[4]) ? count($here[4]) : 0;
            $differences[] = ['field' => 'lines', 'source' => $count(count($imported->lines)), 'here' => $count($hereLines)];
            [$total] = $this->invoiceTotals([$existing]);
            if ($total !== $imported->total() || $existing->currency !== $imported->currency) {
                $differences[] = ['field' => 'total', 'source' => LedgerAmounts::words(new Money($imported->total(), $imported->currency)), 'here' => LedgerAmounts::words(new Money($total, $existing->currency))];
            }
        }

        return $differences;
    }

    /**
     * The source's id for a record as a line may name it: withheld where the id itself holds what could
     * be a card's number, read strictly, which is written nowhere.
     *
     * @param  string  $externalId  The source's id.
     */
    private static function referenceOf(string $externalId): string
    {
        return PaymentCardDigits::payerEntry()->holds($externalId) ? self::WITHHELD_REFERENCE : $externalId;
    }

    /**
     * The source's id in one of the import's keys, as a line may name it; null for no key.
     *
     * @param  ?string  $key  The key.
     * @param  string  $prefix  The front of every key of its type from the source.
     */
    private static function sourceIdOf(?string $key, string $prefix): ?string
    {
        return $key === null ? null : self::referenceOf(substr($key, strlen($prefix)));
    }

    /**
     * The person here a source's person is linked to; null when they are not placed.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $personReference  The source's id for the person.
     */
    private function payerOf(int $pluginId, string $personReference): ?Person
    {
        $link = $this->links->find($pluginId, ImportLinkType::Person, $personReference);

        return $link === null ? null : Person::query()->whereKey($link->localId())->first();
    }

    /**
     * What an invoice brought stands at, to set beside what the source gives now: its payer, type, due
     * day, currency and lines with their taxes.
     *
     * @param  Invoice  $invoice  The invoice.
     * @return array<array-key, mixed>
     */
    private function getInvoiceDetails(Invoice $invoice): array
    {
        $lines = $this->reader->linesOf($invoice);
        $taxes = [];
        foreach (InvoiceLineTax::query()->whereIn('invoice_line_id', array_map(static fn (InvoiceLine $line): int => $line->id, $lines))->orderBy('position')->get() as $tax) {
            $taxes[$tax->invoice_line_id][] = [$tax->name, $tax->rate_millionths, $tax->amount];
        }

        return [
            $invoice->payer_person_id,
            $invoice->type->value,
            $invoice->due_on,
            $invoice->currency,
            array_map(static fn (InvoiceLine $line): array => [$line->type->value, $line->words, $line->amount, $line->term_starts_on, $line->term_ends_on, $taxes[$line->id] ?? []], $lines),
        ];
    }

    /**
     * What the source gives of an invoice now, in the shape of {@see getInvoiceDetails()}.
     *
     * @param  Person  $payer  Its payer here.
     * @param  ImportedInvoice  $imported  The invoice as the source gives it.
     * @return array<array-key, mixed>
     */
    private static function getSourceInvoiceDetails(Person $payer, ImportedInvoice $imported): array
    {
        return [
            $payer->id,
            $imported->type->value,
            $imported->dueOn,
            $imported->currency,
            array_map(static fn (PricedLine $line): array => [
                $line->item->type->value,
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
     * @param  string  $source  The public id of the source's plugin record.
     * @param  list<string>  $references  The source's ids.
     * @return list<Invoice>
     */
    private function broughtInvoices(string $source, array $references): array
    {
        $invoices = [];
        foreach (array_chunk(array_values(array_unique($references)), self::CHUNK) as $chunk) {
            $keys = array_map(static fn (string $reference): string => self::invoiceKey($source, $reference), $chunk);
            foreach (Invoice::query()->whereIn('origin_key', $keys)->where('brought_by_import', true)->orderBy('id')->get() as $invoice) {
                $invoices[] = $invoice;
            }
        }

        return $invoices;
    }

    /**
     * The payments brought here from a source for some of its ids.
     *
     * @param  string  $source  The public id of the source's plugin record.
     * @param  list<string>  $references  The source's ids.
     * @return list<Payment>
     */
    private function broughtPayments(string $source, array $references): array
    {
        $payments = [];
        foreach (array_chunk(array_values(array_unique($references)), self::CHUNK) as $chunk) {
            $keys = array_map(static fn (string $reference): string => self::paymentKey($source, $reference), $chunk);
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
