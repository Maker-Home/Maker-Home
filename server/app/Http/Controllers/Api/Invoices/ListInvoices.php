<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Invoices;

use App\Contracts\People\PersonRepository;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Http\Requests\Invoices\ListInvoicesRequest;
use App\Http\Resources\Ledger\LedgerInvoice;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PayerVisibility;
use App\Services\Lists\DayRanges;
use App\Services\RateLimits\AfterTransactions;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Ledger\InvoiceFilter;
use App\Support\Refusal;

/**
 * List and search invoices (docs/design.md ADM-1, PAY-5): every invoice, by payer, type, where it stands,
 * when it was raised and whether it is overdue, the newest first. Where an invoice stands is worked out
 * from the ledger's rows in the query that lists it, never stored. Every field of an invoice is of the
 * visibility class `money`, and its payer is named whole, so the list is refused, filtered or not, to a
 * caller who may not see the money of everyone or does not hold the permission to view people, as the permission function says, naming the
 * permission that would show the first it lacks (SEC-10, API-5, R129): its rows would otherwise be left
 * out one by one, and their count would tell what the rows do not. The refusal is
 * counted as a security event once the operation's transaction has ended (SEC-28). A payer not on file
 * keeps every invoice out.
 */
final readonly class ListInvoices
{
    /**
     * @param  LedgerReader  $reader  The ledger.
     * @param  PersonRepository  $people  The payer asked for.
     * @param  PayerVisibility  $visibility  Whether the caller may see every payer's money and name.
     * @param  RefusedPermissions  $refusals  Counts a refusal as a security event.
     * @param  AfterTransactions  $after  Waits for the operation's transaction to end.
     * @param  DayRanges  $ranges  Resolves a preset of days.
     */
    public function __construct(
        private LedgerReader $reader,
        private PersonRepository $people,
        private PayerVisibility $visibility,
        private RefusedPermissions $refusals,
        private AfterTransactions $after,
        private DayRanges $ranges,
    ) {}

    /**
     * One page of the invoices.
     *
     * @param  ListInvoicesRequest  $request  The filters and the page.
     * @return Page<LedgerInvoice>|Refusal A refusal with code `permissionMissing` for a caller who may not
     *                                     see the money of every payer or the permission to view people, `secondFactorNeeded` where only
     *                                     their roles would let them and those powers are not live, or
     *                                     `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListInvoicesRequest $request): Page|Refusal
    {
        $caller = Caller::of($request);
        $everyone = $this->visibility->forEveryone($caller);
        if ($everyone !== true) {
            $this->after->run(function () use ($caller): void {
                $this->refusals->countPermissionRefusal($caller->logName());
            });

            return $everyone;
        }
        $payer = null;
        $personId = $request->personId();
        if ($personId !== null) {
            $payer = $this->people->find($personId);
            if ($payer === null) {
                return Page::empty($request->page());
            }
        }
        $page = $this->reader->invoices(new InvoiceFilter($payer, $request->type(), $request->state(), $request->raisedFrom($this->ranges), $request->raisedBefore($this->ranges), $request->overdue()), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems(array_values(array_map(LedgerInvoice::of(...), $this->reader->views($page->items))));
    }
}
