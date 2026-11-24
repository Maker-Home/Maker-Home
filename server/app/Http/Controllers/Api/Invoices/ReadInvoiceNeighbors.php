<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Invoices;

use App\Contracts\People\PersonRecords;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Http\Requests\Invoices\ReadInvoiceNeighborsRequest;
use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\Ledger\Invoice;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PayerSight;
use App\Services\Lists\DayRanges;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Api\Neighbors;
use App\Support\Ledger\InvoiceFilter;
use App\Support\Ledger\LedgerReferences;
use App\Support\Refusal;

/**
 * Read where an invoice stands in a list of invoices (docs/design.md ADM-1, R526): the invoices before and
 * after it under the list's own filters, the newest first, its place and the total, so that an invoice's
 * page can step through the list it was opened from. Each neighbor is named by its short reference. The
 * list is worked out afresh and nothing is kept. It is read as the list is: refused to a caller who may
 * not see the money and the name of every payer, naming the permission that would show the first it
 * lacks, and counted as a security event once the operation's transaction has ended (SEC-28). A payer
 * not on file keeps every invoice out. An invoice that is no longer in the list keeps its place. An
 * invoice whose payer the caller may not name is answered not found, as for an id that names nothing
 * (R129).
 */
final readonly class ReadInvoiceNeighbors
{
    /**
     * @param  LedgerReader  $reader  The ledger.
     * @param  PersonRecords  $people  The payer asked for.
     * @param  PayerSight  $sight  Whether the caller may see every payer's money and name.
     * @param  RefusedPermissions  $refusals  Counts a refusal as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     */
    public function __construct(
        private LedgerReader $reader,
        private PersonRecords $people,
        private PayerSight $sight,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
        private DayRanges $ranges,
    ) {}

    /**
     * The invoice's place.
     *
     * @param  ReadInvoiceNeighborsRequest  $request  The list's filters.
     * @param  Invoice  $invoiceId  The invoice the path named.
     * @return ListNeighbors|Refusal A refusal with code `permissionMissing` for a caller who may not see
     *                               the money and the name of every payer, or `secondFactorNeeded` where
     *                               only their roles would let them and those powers are not live.
     */
    public function __invoke(ReadInvoiceNeighborsRequest $request, Invoice $invoiceId): ListNeighbors|Refusal
    {
        $caller = Caller::of($request);
        $everyone = $this->sight->forEveryone($caller);
        if ($everyone !== true) {
            $this->after->run(function () use ($caller): void {
                $this->refusals->refusedPermission($caller->logName());
            });

            return $everyone;
        }
        $payer = null;
        $personId = $request->personId();
        if ($personId !== null) {
            $payer = $this->people->find($personId);
            if ($payer === null) {
                return ListNeighbors::of(Neighbors::none());
            }
        }
        $neighbors = $this->reader->invoiceNeighbors(new InvoiceFilter($payer, $request->type(), $request->state(), $request->raisedFrom($this->ranges), $request->raisedBefore($this->ranges), $request->overdue()), $invoiceId);

        return ListNeighbors::of($neighbors->map(static fn (Invoice $invoice): ListNeighbor => new ListNeighbor($invoice->publicId(), LedgerReferences::of($invoice->public_id))));
    }
}
