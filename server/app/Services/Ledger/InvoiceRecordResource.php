<?php

declare(strict_types=1);

namespace App\Services\Ledger;

use App\Contracts\PathRecordResource;
use App\Http\Controllers\Api\Invoices\ReadInvoice;
use App\Http\Resources\Ledger\LedgerInvoice;
use App\Models\Ledger\Invoice;
use App\Services\Payments\CreditFirstCharges;
use App\Support\Api\Caller;
use App\Support\Api\ReadPermission;
use App\Support\Api\ResolvedPath;

/**
 * An invoice as its read gives it, built again under the locks a payment of it with the saved method takes,
 * for the check of that write's `If-Match` (docs/design.md API-26, PAY-5, PAY-16): its payer's payment-methods
 * lock, then their ledger lock, the first two steps of the ledger's one order ({@see Ledger}), under which every
 * line, adjustment and payment of the invoice is written; then what {@see ReadInvoice} answers. So the amount a
 * person pays is the one they were shown. Nothing to a caller without the permission the read declares
 * ({@see ReadPermission}).
 */
final readonly class InvoiceRecordResource implements PathRecordResource
{
    /** The path parameter that names an invoice. */
    public const string PARAMETER = 'invoiceId';

    /**
     * @param  Ledger  $ledger  The payer's locks.
     * @param  LedgerReader  $reader  The invoice as read.
     * @param  CreditFirstCharges  $credits  What of the payer's credit would come off it.
     * @param  ReadPermission  $reads  Whether the caller holds the permission the read declares.
     */
    public function __construct(
        private Ledger $ledger,
        private LedgerReader $reader,
        private CreditFirstCharges $credits,
        private ReadPermission $reads,
    ) {}

    /**
     * Take the payer's locks, and answer the invoice as its read would.
     *
     * @param  ResolvedPath  $path  The path's records, the invoice among them.
     * @param  Caller  $caller  Who is calling.
     *
     * @throws \RuntimeException When another write of the payer's charges or ledger holds a lock past the wait.
     */
    #[\Override]
    public function lockAndGet(ResolvedPath $path, Caller $caller): ?LedgerInvoice
    {
        $named = $path->records[self::PARAMETER] ?? null;
        if (! $named instanceof Invoice || ! $this->reads->isGrantedFor($caller, ReadInvoice::class, $named)) {
            return null;
        }
        $payer = $this->reader->view($named)->payer;
        $this->ledger->lockToCharge($payer->id);
        $this->ledger->lockLedgersOf([], [$payer->id]);
        $view = $this->reader->view($named);

        return LedgerInvoice::of($view, $this->credits->ofInvoice($view));
    }
}
