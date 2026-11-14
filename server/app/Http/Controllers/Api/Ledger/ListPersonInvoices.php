<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Ledger;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Ledger\LedgerInvoice;
use App\Models\Ledger\Invoice;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Support\Api\Page;
use App\Support\Ledger\InvoiceFilter;
use App\Support\Refusal;

/**
 * List the invoices a person pays (docs/design.md PAY-5, PAY-13, POR-6), the newest first, each with what
 * it comes to now. A member reads their own; who else may is the permission function's (PRM-15).
 */
final readonly class ListPersonInvoices
{
    /**
     * @param  LedgerReader  $reader  The ledger.
     */
    public function __construct(private LedgerReader $reader) {}

    /**
     * One page of the person's invoices.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return Page<LedgerInvoice>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        $page = $this->reader->invoices(new InvoiceFilter(payer: $personId), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(fn (Invoice $invoice): LedgerInvoice => LedgerInvoice::of($this->reader->view($invoice)), $page->items), $page->nextCursor);
    }
}
