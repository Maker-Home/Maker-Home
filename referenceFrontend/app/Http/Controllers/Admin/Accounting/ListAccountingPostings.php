<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Accounting;

use App\ApiClient\AccountingBalanceLineList;
use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AccountingPlugin;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/accounting-postings`: the page Accounting postings, the posting log, reached from the accounting plugin's page and from a task of the list Accounting postings (docs/design.md PAY-15, QBO-6,
 * W-150, listAccountingPostings), each record of money's posting to the books, the newest first, a page of
 * the API's list at a time, drawn from what the list declares ({@see AccountingPostingList}), under the
 * list's bar: Views, with Failed and Waits for a person, the Status and Type filters and Clear all. An
 * address the reader had to mend is answered with a redirect to the address as mended. Each row says the
 * record, linking to its page where the admin screens have one, its day and amount, the person with the
 * customer or vendor it posts to in the books (QBO-3), where it stands with the books' own words of its last
 * fault, its tries and next try, and "Open in" the books where it was posted. Retry stands on a posting that
 * failed or waits for a person ({@see RetryAccountingPosting}), Post again on one deleted in the books
 * ({@see RepostAccountingPosting}), each acting in place on the list, drawn disabled with the kit's words for
 * a person who may not retry. Beside Retry, on a posting that waits for a person whose customer or vendor is
 * not in the books yet, Set vendor or Set customer, named by the accounting plugin, opens the pick in a modal
 * ({@see ShowSetAccountingPayee}, QBO-4), carrying the list's address so its save redraws the list, drawn
 * disabled with the kit's words for a person who may not set it. Under the list, Clearing balances,
 * by listAccountingBalances, read in the same round, for the month-end check. The books are named by the
 * accounting plugin's own name where the person may list plugins ({@see AccountingPlugin}). A refusal of
 * the list is the refused page.
 */
final readonly class ListAccountingPostings
{
    /** The page's title. */
    public const string TITLE = 'Accounting postings';

    /** The parts a press on a row redraws: the list. */
    public const string LIST = 'postingsList';

    /**
     * @param  ApiPool  $pool  The request's reads sent together, the balances among them.
     * @param  AccountingPostingList  $postings  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  CurrentPerson  $access  Whether the balances may be read.
     * @param  AccountingPlugin  $books  The books' name.
     * @param  RefusalsForPeople  $refusals  A refused read of the balances as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private AccountingPostingList $postings,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private CurrentPerson $access,
        private AccountingPlugin $books,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the page's cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $list = $this->lists->named(AccountingPostingList::ROUTE, AccountingPostingList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $this->bars->ask($list, $query);
        $this->books->ask();
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->url($list, $query, null), 303);
        }
        $askedPostings = $this->postings->ask($query);
        $askedBalances = $this->access->mayCall('listAccountingBalances') ? $this->pool->listAccountingBalances() : null;
        $postings = $askedPostings->answer();
        if ($postings instanceof Refusal) {
            return $this->pages->refusedPage($postings, AccountingPostingList::OPERATION, self::TITLE);
        }
        $balances = $askedBalances?->answer();
        $filters = $query->withoutPage();

        return new Response($this->views->make('admin.money.accounting.index', [
            'postings' => $postings,
            'bar' => $bar,
            'filtered' => $filters !== [],
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $filters,
            'booksName' => $this->books->name(),
            'booksPlugin' => $this->books->plugin(),
            'listUrl' => $request->getRequestUri(),
            'balances' => $balances instanceof AccountingBalanceLineList ? $balances->items : null,
            'balancesRefusal' => $balances instanceof Refusal ? $this->refusals->forPerson($balances, 'listAccountingBalances') : null,
        ])->render());
    }
}
