<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\CreditPayouts;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Ledger\LedgerPayoutOrder;
use App\Models\Ledger\CreditPayoutOrder;
use App\Models\People\Person;
use App\Services\Ledger\LedgerReader;
use App\Services\Ledger\PayerVisibility;
use App\Services\Ledger\PayoutOrders;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the orders to pay a person's credit out (docs/design.md PAY-41), the newest first, each with where it
 * stands: confirmed, waiting, or lapsed. The layer gives it only to a caller who reaches the person; a caller
 * who may not also be given their money is refused here naming the permission that shows it, exactly as for an
 * id that names nobody, so no page counts records it may not see (SEC-10, R129).
 */
final readonly class ListPersonCreditPayoutOrders
{
    /**
     * @param  LedgerReader  $reader  The ledger.
     * @param  PayoutOrders  $orders  Each order as read, with where it stands.
     * @param  PayerVisibility  $visibility  Whether the caller may be given the person's money.
     */
    public function __construct(
        private LedgerReader $reader,
        private PayoutOrders $orders,
        private PayerVisibility $visibility,
    ) {}

    /**
     * One page of the person's orders.
     *
     * @param  PagedListRequest  $request  The page, and the caller.
     * @param  Person  $personId  The person the path named.
     * @return Page<LedgerPayoutOrder>|Refusal A refusal with code `permissionMissing` for a person whose money the
     *                                         caller may not be given, or `invalidArgument` for a cursor this
     *                                         list did not give.
     *
     * @throws \LogicException When an order's admin is not on file, which a merge never leaves.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        $shown = $this->visibility->forPayersList($request, $personId);
        if ($shown !== true) {
            return $shown;
        }
        $page = $this->reader->payoutOrders($personId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems(array_map(function (CreditPayoutOrder $order): LedgerPayoutOrder {
            $view = $this->orders->view($order);
            if ($view === null) {
                throw new \LogicException('An order names its payer and its admin, both on file.');
            }

            return LedgerPayoutOrder::of($view);
        }, $page->items));
    }
}
