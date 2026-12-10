<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\AccountingPostings;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\AccountingPostings\AccountingBalanceLine;
use App\Services\Accounting\AccountingBalances;
use App\Support\Accounting\ClearingBalance;
use App\Support\Api\CursorPager;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List each clearing account's balance, here and in the books (docs/design.md QBO-8, QBO-7, W-17): for each
 * payment company whose sales the accounting plugin posts, what it holds and has not paid out, worked out
 * from what was posted, beside the books' own balance. The plugin's page and Accounting postings draw it for
 * the check at month end. It asks the books for their balances, so it is read when a page opens and not kept. In
 * the payment plugins' name order, held whole and paged by the shared pager.
 */
final readonly class ListAccountingBalances
{
    /**
     * @param  AccountingBalances  $balances  Works them out.
     * @param  CursorPager  $pager  Pages the list.
     */
    public function __construct(
        private AccountingBalances $balances,
        private CursorPager $pager,
    ) {}

    /**
     * One page of them.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<AccountingBalanceLine>|Refusal A refusal with code `unavailable` where no accounting plugin is on.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        $all = $this->balances->all();
        if ($all instanceof Refusal) {
            return $all;
        }
        $sliced = $this->pager->slice($all, $request->page(), static fn (ClearingBalance $balance): string => $balance->paymentPlugin, boundTo: 'accountingBalances');
        if ($sliced instanceof Refusal) {
            return $sliced;
        }

        return $sliced->withItems(array_map(AccountingBalanceLine::of(...), $sliced->items));
    }
}
