<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Contracts\Capabilities\ImportedRecord;
use App\Enums\Imports\ImportLinkType;
use App\Enums\Imports\ImportOutcome;
use App\Enums\Integrations\ImportType;
use App\Models\Integrations\PluginRecord;
use App\Models\Ledger\Invoice;
use App\Models\Ledger\InvoiceLine;
use App\Models\Ledger\InvoiceLineTax;
use App\Models\Ledger\Payment;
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
use App\Support\Integrations\PaymentCardDigits;
use App\Support\Ledger\LineTax;
use App\Support\Ledger\NewInvoice;
use App\Support\Ledger\NewPayment;
use App\Support\Ledger\PricedLine;
use App\Support\Memberships\Money;
use App\Support\Refusal;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Places a source's invoices and payments (docs/design.md MIG-2, MIG-3, MIG-22, MIG-23, D179), writing
 * only through the ledger's silent writer, as the import, each record in a transaction of its own: what
 * it brings is marked as the import's, announces nothing, runs no handler of a paid line, sends nothing and
 * moves no date.
 *
 * An invoice is the ledger's under the import's own key for it, made of the source plugin's public id and
 * the source's id (`import:<plugin>:invoice:<id>`), kept as its origin key and nowhere else, and a payment
 * under the same reference for a payment; so a second run finds what it brought, and the ledger itself
 * answers a second write of one with the first. Its lines are for its payer, by the payer's public id, as
 * a fee raised by hand is. Its payer is the person the source's person is linked to; a record whose
 * person is not placed is listed, and is brought by a later run once they are. A payer's records are
 * placed together, invoices first, so a payment can pay the lines of one brought in the same run: a
 * payment pays the invoices it names, in order, each up to what the source allocated to it where the
 * source says, and every line above nothing of it in order; what is left is a credit to the payer, as the
 * ledger keeps it. One that names an invoice not brought is listed until it is. A donation's payment is
 * not brought until donations are, and is counted on a line of its own rather than listed, so it is never
 * a record that waits. The payment is brought as the source's payment says, received in full, and what each
 * refund of the source gave back of it is brought as a refund of it ({@see bringRefunds()}, R498): under the
 * import's key for that refund and that payment together (`import:<plugin>:refund:<id>:payment:<id>`), so
 * a refund the source split over two payments is brought once on each, marked as the import's, dated the
 * source's day, telling nobody and moving no paid-through day. A share brought before that the source now
 * gives as another amount, and one the source no longer gives, is listed by the payer and left (P7). A
 * share of a payment not brought waits with it.
 *
 * A ledger row is never changed. A record brought before that the source gives as it was is left
 * unchanged; one the source has changed since, a payment it has since allocated otherwise included, is
 * left as it was brought and refused, with words that say so, for an admin to correct here by hand. An
 * invoice the source voided is not brought, and one brought before it was voided is listed for an admin
 * to void here; a whole read lists each invoice and payment brought here that the source no longer gives,
 * by its payer. A payment whose payment company's id another payment brought from the source carries is
 * refused, naming the other, since one payment the source holds under two ids would be brought twice.
 * What the source gives of a payment beyond the ledger's own facts, the payment company's id for it, the
 * card's last four digits and what it was allocated to, is kept beside it ({@see ImportedPaymentDetails}),
 * the first two brought up to date by a later run. A record that holds more of a card than its last four
 * digits, in any field, is refused whole: nothing of it is written, and its line carries none of its text,
 * nor its id where the id is what holds it; its amount, which is no part of a card, still counts towards
 * the source's totals.
 *
 * A dry run places each payer's records in a savepoint of their own, works out what is here of them, and
 * rolls the savepoint back at once, so the ledger's lock on that payer is held only while their records
 * are placed and never until the run ends.
 *
 * For a whole run of a source that gives outlines ({@see ImportOutlines}), the source's figures come from
 * the outlines, which are whole: the counts, what the invoices come to by the source's own figure and what
 * is owed of them, what the payments come to and what was refunded of them, and what is here that the
 * source no longer gives. A voided invoice is handled from its outline. A document read in full is placed
 * as above, and what was read of it is kept ({@see ImportedDocuments}) once its payer is placed. One that
 * waits for a full read is listed where its payer is not placed, and otherwise counted as still to bring.
 * An incremental run's outlines are not whole (MIG-6): what it read in full is placed and kept as above,
 * a document of a payer not placed is listed, and nothing is listed as gone, a voided invoice brought
 * before included, nor measured for a comparison.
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

    /** The words of a record the source changed after it was brought. */
    private const string CHANGED_SINCE = 'The source changed it after it was imported. A row of the ledger is never changed, so it is left as it was imported: correct it here manually.';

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
     * whole read also lists what is here that the source no longer gives.
     *
     * @param  int  $pluginId  The source's plugin record.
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
    public function placeAll(int $pluginId, ?array $invoices, ?array $payments, ImportTally $tally, bool $wholeRun = true, bool $paymentsWhole = true, bool $dryRun = false, ?ImportOutlines $outlines = null): ImportedMoneyFigures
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
            $place = function () use ($pluginId, $source, $payer, $ofInvoices, $ofPayments, $currency, $tally, $figures, $providerReferences, $fromOutlines, $outlined, $measured): void {
                foreach ($ofInvoices as $record) {
                    $this->placeInvoice($source, $payer, $record, $currency, $tally, $figures, ! $fromOutlines);
                }
                foreach ($ofPayments as $record) {
                    $this->placePayment($source, $payer, $record, $currency, $tally, $figures, $providerReferences, ! $fromOutlines);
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
            $this->placeOutlines($pluginId, $source, $outlines, $read, $tally, $figures);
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
            // A list is counted as gone from only where it was shown whole: the outlines always are.
            $readInFull = static fn (?array $records): array => array_values(array_map(static fn (ImportedRecord $record): string => self::referenceOf($record->externalId), $records ?? []));
            if ($invoices !== null) {
                $figures->invoicesGone = $this->listGone($source, ImportType::Invoices, [...$figures->invoices, ...$figures->voidedInvoices, ...($fromOutlines ? $readInFull($invoices) : [])], $tally);
            }
            if ($payments !== null && ($paymentsWhole || $fromOutlines)) {
                $figures->paymentsGone = $this->listGone($source, ImportType::Payments, [...$figures->payments, ...($fromOutlines ? $readInFull($payments) : [])], $tally);
            }
        }

        return $figures;
    }

    /**
     * Handle what the outlines give that was not placed from a full read: the source's figures of every
     * document; each voided invoice, listed to void here where it was brought; and each document that
     * waits for a full read, listed where its payer is not placed and counted as still to bring otherwise.
     * A document whose full read matched what was kept is neither: it is here as it was brought, or was
     * listed when it was read.
     *
     * @param  int  $pluginId  The source's plugin record.
     * @param  string  $source  The public id of the source's plugin record.
     * @param  ImportOutlines  $outlines  The outlines.
     * @param  array<string, array<string, true>>  $read  The source's ids read in full this run, by type.
     * @param  ImportTally  $tally  What the run has done.
     * @param  ImportedMoneyFigures  $figures  Added to.
     */
    private function placeOutlines(int $pluginId, string $source, ImportOutlines $outlines, array $read, ImportTally $tally, ImportedMoneyFigures $figures): void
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
                    // An incremental run lists nothing as gone: an invoice voided after it was brought waits for the full run.
                    continue;
                }
                $existing = Invoice::query()->where('origin_key', self::invoiceKey($source, $record->externalId))->first();
                if ($existing === null) {
                    $tally->count(ImportOutcome::Unchanged);

                    continue;
                }
                $figures->voidedHere++;
                $tally->gone($type, $reference, 'The source voided it after it was brought. The import changes no row of the ledger: void it here.', $existing->payer_person_id);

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
            self::list($tally, $type, $reference, ImportRowProblem::holdsCardNumber($record) ? ImportRowProblem::cardDetails() : new ImportRowProblem($payer === null ? 'It does not name the person who pays it.' : 'The person who pays it is not placed.'));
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
            self::list($tally, $type, $reference, ImportRowProblem::holdsCardNumber($record) ? ImportRowProblem::cardDetails() : new ImportRowProblem($payer === null ? 'It does not name the person who paid.' : 'The person who paid is not placed.'));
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
     * them are brought here, and for a whole run how many brought here the source no longer gives or has
     * voided, what the invoices come to, what is owed of them and what the payments come to, on both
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
     * @param  ?Person  $payer  The person here who pays it; null when they are not placed.
     * @param  ImportedRecord  $record  The record.
     * @param  string  $currency  The organization's currency.
     * @param  ImportTally  $tally  What the run has done.
     * @param  ImportedMoneyFigures  $figures  What the run read; added to.
     * @param  bool  $countsSource  Whether it adds to the source's figures; false where outlines give them.
     */
    private function placeInvoice(string $source, ?Person $payer, ImportedRecord $record, string $currency, ImportTally $tally, ImportedMoneyFigures $figures, bool $countsSource = true): void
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
            self::list($tally, $type, $reference, $imported);

            return;
        }
        $existing = Invoice::query()->where('origin_key', $key)->first();
        if ($imported->voidedOn !== null) {
            $figures->voidedInvoices[] = $reference;
            if ($existing === null) {
                $tally->count(ImportOutcome::Unchanged);

                return;
            }
            $figures->voidedHere++;
            $tally->gone($type, $reference, 'The source voided it after it was brought. The import changes no row of the ledger: void it here.', $existing->payer_person_id);

            return;
        }
        if ($countsSource) {
            $figures->invoices[] = $reference;
            $figures->invoiced += $imported->sourceTotal();
            $figures->owed += $imported->owedAtSource();
        }
        if ($payer === null) {
            $tally->unplaced($type, $reference, 'The person who pays it is not placed.');

            return;
        }
        if ($existing !== null) {
            if ($this->getInvoiceDetails($existing) === self::getSourceInvoiceDetails($payer, $imported)) {
                $tally->count(ImportOutcome::Unchanged);
            } else {
                $tally->refused($type, $reference, self::CHANGED_SINCE);
            }

            return;
        }
        $raisedAt = $imported->raisedOn === null ? null : $this->days->momentOf($imported->raisedOn);
        $brought = $this->connections->connection()->transaction(fn (): Invoice|Refusal => $this->ledger->bringInvoice(new NewInvoice($payer, $imported->type, $imported->lines, $imported->dueOn, originKey: $key, raisedAt: $raisedAt)));
        if ($brought instanceof Refusal) {
            $tally->refused($type, $reference, $brought->message);

            return;
        }
        $tally->count(ImportOutcome::Made);
    }

    /**
     * Place one record of payments.
     *
     * @param  string  $source  The public id of the source's plugin record.
     * @param  ?Person  $payer  The person here who paid it; null when they are not placed.
     * @param  ImportedRecord  $record  The record.
     * @param  string  $currency  The organization's currency.
     * @param  ImportTally  $tally  What the run has done.
     * @param  ImportedMoneyFigures  $figures  What the run read; added to.
     * @param  \ArrayObject<string, string>  $providerReferences  The payment company's ids of the payments this run brought, each with the source's id of its payment; added to.
     * @param  bool  $countsSource  Whether it adds to the source's figures; false where outlines give them.
     */
    private function placePayment(string $source, ?Person $payer, ImportedRecord $record, string $currency, ImportTally $tally, ImportedMoneyFigures $figures, \ArrayObject $providerReferences, bool $countsSource = true): void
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
            self::list($tally, $type, $reference, $imported);

            return;
        }
        if ($imported->donation) {
            // Counted on a line of its own, never listed, so it never waits and never keeps a run reading everything.
            return;
        }
        if ($payer === null) {
            $tally->unplaced($type, $reference, 'The person who paid is not placed.');

            return;
        }
        $key = self::paymentKey($source, $record->externalId);
        $existing = $this->reader->paymentByReference($key);
        if ($existing !== null) {
            $this->compareBrought($source, $existing, $payer, $imported, $reference, $tally);

            return;
        }
        if ($imported->providerReference !== null) {
            $prefix = self::paymentKey($source, '');
            $other = $providerReferences[$imported->providerReference] ?? self::sourceIdOf($this->details->findOtherWithProviderReference($prefix, $imported->providerReference, $key), $prefix);
            if ($other !== null) {
                $tally->refused($type, $reference, "The payment company's id for it is that of another payment brought from the source, {$other}: one payment may be held there under two ids. Decide which is the one, and record the other here manually if it is a payment of its own.");

                return;
            }
        }
        $lines = [];
        $upTo = [];
        foreach ($imported->allocations as [$invoiceReference, $allocated]) {
            $invoice = Invoice::query()->where('origin_key', self::invoiceKey($source, $invoiceReference))->first();
            if ($invoice === null || ! $invoice->brought_by_import) {
                $tally->unplaced($type, $reference, "It pays an invoice that is not brought here, {$invoiceReference}.");

                return;
            }
            if ($invoice->payer_person_id !== $payer->id) {
                $tally->unplaced($type, $reference, "It pays an invoice of someone else here, {$invoiceReference}.");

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
            $tally->refused($type, $reference, $brought->message);

            return;
        }
        if ($imported->providerReference !== null) {
            $providerReferences[$imported->providerReference] = $reference;
        }
        $this->bringRefunds($source, $brought, $imported, $tally);
        $tally->count(ImportOutcome::Made);
    }

    /**
     * Set a payment the source gives beside the one brought before: refused where the source has changed
     * it since, its allocations included, else unchanged, its payment company's id and card's last digits
     * brought up to date and the refunds the source gives of it brought.
     *
     * @param  string  $source  The public id of the source's plugin record.
     * @param  Payment  $existing  The payment brought before.
     * @param  Person  $payer  Its payer here.
     * @param  ImportedPayment  $imported  The payment as the source gives it now.
     * @param  string  $reference  The source's id for it, as a line names it.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function compareBrought(string $source, Payment $existing, Person $payer, ImportedPayment $imported, string $reference, ImportTally $tally): void
    {
        $type = ImportType::Payments->value;
        if ($existing->payer_person_id !== $payer->id || $existing->amount !== $imported->amount || $existing->currency !== $imported->currency || $existing->received_on !== $imported->receivedOn || $existing->method !== $imported->method) {
            $tally->refused($type, $reference, self::CHANGED_SINCE);

            return;
        }
        $broughtWith = $this->details->of($existing)?->source_allocations;
        if ($broughtWith !== null && $broughtWith !== $imported->allocations) {
            $tally->refused($type, $reference, 'The source has allocated it otherwise since it was imported: to other invoices, or other amounts of them. A row of the ledger is never changed, so it is left as it was imported: correct it here manually.');

            return;
        }
        $kept = $this->connections->connection()->transaction(fn (): bool => $this->details->keep($existing, $imported->providerReference, $imported->cardLastDigits));
        $refunded = $this->bringRefunds($source, $existing, $imported, $tally);
        $tally->count($kept || $refunded ? ImportOutcome::Changed : ImportOutcome::Unchanged);
    }

    /**
     * Bring what each refund of the source gave back of a payment brought here, and say whether any was
     * written (R498): each share not here is brought, each in a transaction of its own; one here as the
     * source gives it is left; one here of another amount, or one here that the source no longer gives, is
     * listed by the payer and left, since a row of the ledger is never changed (P7). A refund the ledger
     * refuses, or one the source gives without its day or amount, is listed with why.
     *
     * @param  string  $source  The public id of the source's plugin record.
     * @param  Payment  $payment  The payment, brought here.
     * @param  ImportedPayment  $imported  The payment as the source gives it now.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function bringRefunds(string $source, Payment $payment, ImportedPayment $imported, ImportTally $tally): bool
    {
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
                    $tally->difference(self::REFUNDS_TYPE, self::referenceOf($refundId), 'The source changed what this refund gave back of a payment after it was brought. A row of the ledger is never changed, so it is left as it was imported: correct it here manually.', $payment->payer_person_id);
                }

                continue;
            }
            $brought = $this->connections->connection()->transaction(fn (): Refund|Refusal => $this->ledger->bringRefund($payment, $key, $amount, $givenBackOn));
            if ($brought instanceof Refusal) {
                $tally->difference(self::REFUNDS_TYPE, self::referenceOf($refundId), 'A refund of a payment brought here is not brought: '.$brought->message, $payment->payer_person_id);

                continue;
            }
            $written = true;
        }
        foreach ($imported->refundsNotGivenWhole as $refundId) {
            $given[self::refundKey($source, $refundId, $paymentId)] = true;
            $tally->difference(self::REFUNDS_TYPE, self::referenceOf($refundId), 'The source gives no day or no amount for this refund of a payment, so it is not brought: record it here manually.', $payment->payer_person_id);
        }
        foreach (Refund::query()->where('payment_id', $payment->id)->where('brought_by_import', true)->orderBy('id')->get() as $here) {
            if (! isset($given[$here->reference])) {
                $tally->difference(self::REFUNDS_TYPE, self::referenceOf(self::refundIdOf($here->reference, $source)), 'The source no longer gives this refund of a payment brought here. A row of the ledger is never changed, so it is left as it was imported: correct it here manually.', $payment->payer_person_id);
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
        $paid = $this->broughtPayments($source, $payments);
        $figures->paymentsHere += count($paid);
        $figures->paidHere += array_sum(array_map(static fn (Payment $payment): int => $payment->amount, $paid));
        foreach (array_chunk(array_map(static fn (Payment $payment): int => $payment->id, $paid), self::CHUNK) as $chunk) {
            $refunds = Refund::query()->whereIn('payment_id', $chunk)->where('brought_by_import', true)->orderBy('id')->get(['id', 'payment_id']);
            $figures->refundedHere += count(array_unique(array_map(static fn (Refund $refund): int => $refund->payment_id, $refunds->all())));
            $figures->refundedTotalHere += array_sum($this->reader->refundTotals(array_values(array_map(static fn (Refund $refund): int => $refund->id, $refunds->all()))));
        }
    }

    /**
     * List each record of a type brought here from a source that a whole read did not give, by the source's
     * id and the payer here, for an admin to void here (R117), and answer how many.
     *
     * @param  string  $source  The public id of the source's plugin record.
     * @param  ImportType  $type  Invoices or payments.
     * @param  list<string>  $read  The source's ids read of the type, as lines name them.
     * @param  ImportTally  $tally  What the run has done.
     */
    private function listGone(string $source, ImportType $type, array $read, ImportTally $tally): int
    {
        $given = array_fill_keys($read, true);
        $invoices = $type === ImportType::Invoices;
        $prefix = $invoices ? self::invoiceKey($source, '') : self::paymentKey($source, '');
        $pattern = addcslashes($prefix, '\\%_').'%';
        $rows = $invoices
            ? array_map(static fn (Invoice $invoice): array => [(string) $invoice->origin_key, $invoice->payer_person_id], Invoice::query()->where('origin_key', 'like', $pattern)->where('brought_by_import', true)->orderBy('id')->get()->all())
            : array_map(static fn (Payment $payment): array => [$payment->reference, $payment->payer_person_id], Payment::query()->where('reference', 'like', $pattern)->where('brought_by_import', true)->orderBy('id')->get()->all());
        $gone = 0;
        foreach ($rows as [$key, $payerId]) {
            $reference = self::referenceOf(substr($key, strlen($prefix)));
            if (isset($given[$reference])) {
                continue;
            }
            $gone++;
            $tally->gone($type->value, $reference, 'The source no longer gives it: it was voided or deleted there. The import changes no row of the ledger: void it here.', $payerId);
        }

        return $gone;
    }

    /**
     * List a record that cannot be brought: refused where a rule here refuses it, else not placed.
     *
     * @param  ImportTally  $tally  What the run has done.
     * @param  string  $type  Its type at the source.
     * @param  string  $reference  The source's id for it, or {@see WITHHELD_REFERENCE}.
     * @param  ImportRowProblem  $problem  Why.
     */
    private static function list(ImportTally $tally, string $type, string $reference, ImportRowProblem $problem): void
    {
        if ($problem->refused) {
            $tally->refused($type, $reference, $problem->reason);

            return;
        }
        $tally->unplaced($type, $reference, $problem->reason);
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
