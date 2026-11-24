<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Invoices;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Ledger\LedgerInvoice;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PayerSight;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Ledger\InvoiceFilter;
use App\Support\Refusal;

/**
 * List the invoices a person pays (docs/design.md PAY-5, PAY-13, POR-6), the newest first, each with what
 * it comes to now. A member reads their own; who else may is the permission function's (PRM-15). The layer
 * gives it only to a caller who may name the person; a caller who may not also be given their money is
 * answered not found here, exactly as for an id that names nobody, so no page counts records it may not
 * see (SEC-10, R129).
 */
final readonly class ListPersonInvoices
{
    /**
     * @param  LedgerReader  $reader  The ledger.
     * @param  PayerSight  $sight  Whether the caller may be given the person's money.
     */
    public function __construct(
        private LedgerReader $reader,
        private PayerSight $sight,
    ) {}

    /**
     * One page of the person's invoices.
     *
     * @param  PagedListRequest  $request  The page, and the caller.
     * @param  Person  $personId  The person the path named.
     * @return Page<LedgerInvoice>|Refusal A refusal with code `notFound` for a person whose money the
     *                                     caller may not be given, or `malformed` for a cursor this list did
     *                                     not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        $shown = $this->sight->forPayersList(Caller::of($request), $personId);
        if ($shown !== true) {
            return $shown;
        }
        $page = $this->reader->invoices(new InvoiceFilter(payer: $personId), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(fn (Invoice $invoice): LedgerInvoice => LedgerInvoice::of($this->reader->view($invoice)), $page->items), $page->nextCursor);
    }
}
