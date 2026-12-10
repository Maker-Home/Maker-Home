<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Reimbursements;

use App\ApiClient\AccountingRecordType;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\RecordPostings;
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
 * `GET /admin/reimbursements` and `GET /admin/reimbursements/all`: the Waiting and All tabs of the treasurer's
 * page Reimbursements (docs/design.md PAY-76 to PAY-78, ADM-1, listReimbursementRequests), the oldest request
 * first, a page at a time by the API's cursor. Each is drawn from what its list declares
 * ({@see ReimbursementLists}): its address is read by the list's reader, and over the requests stands the list's
 * bar ({@see ListBars}), sent by its Apply, then Clear all; an address the reader had to mend is answered with a
 * redirect to the address as mended. Waiting offers Approve and Decline on each request, All offers Void on a
 * request that may be voided now, each drawn disabled for a person who may not give that answer. The route says
 * which tab it is. On All, for a person who may read the postings to the books (PAY-15), each request credited
 * says where its credit's posting stands, in a column Books, by listAccountingPostings for the credit
 * ({@see RecordPostings}), and each request paid out says where the posting of the instructor payment that
 * paid it stands, every row's read sent together once the list is given; a request not yet paid, or with no
 * posting, has its cell blank. No request has a page of its own.
 */
final readonly class ShowReimbursementList
{
    /**
     * @param  ReimbursementLists  $lists  The lists' calls to the API.
     * @param  ListRegistry  $registry  The registered lists, these among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  ReimbursementsTabs  $tabs  The tabs the person may not open.
     * @param  Factory  $views  Blade.
     * @param  RecordPostings  $postings  The credits' postings, on All.
     * @param  CurrentPerson  $access  Whether the person may read the postings.
     */
    public function __construct(
        private ReimbursementLists $lists,
        private ListRegistry $registry,
        private ListBars $bars,
        private AdminAnswers $pages,
        private ReimbursementsTabs $tabs,
        private Factory $views,
        private RecordPostings $postings,
        private CurrentPerson $access,
    ) {}

    /**
     * The tab.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     * @param  string  $tab  Which tab: the route's name of Waiting or of All.
     */
    public function __invoke(Request $request, string $tab): Response|RedirectResponse
    {
        $unopened = $this->pages->unlessRoleGives(ReimbursementLists::OPERATION, ReimbursementsTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $list = $this->registry->named($tab, ReimbursementLists::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        // What the bar reads goes in the first round; the list itself once the address stands.
        $this->bars->ask($list, $query);
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $waiting = $tab === ReimbursementLists::WAITING;
        $listed = $waiting ? $this->lists->waitingPage($query) : $this->lists->allPage($query);
        if ($listed instanceof Refusal) {
            return $this->pages->refusedPage($listed, ReimbursementLists::OPERATION, ReimbursementsTabs::TITLE);
        }
        $filters = $query->withoutPage();
        $cursor = $query->get(ListDeclaration::CURSOR);
        $books = ! $waiting && $this->access->mayCall('listAccountingPostings');
        $askedPostings = [];
        if ($books) {
            foreach ($listed->items as $one) {
                if ($one->credit !== null) {
                    $askedPostings[$one->id] = $this->postings->ask(AccountingRecordType::ReimbursementCredit, $one->credit);
                } elseif ($one->instructorPayment !== null) {
                    $askedPostings[$one->id] = $this->postings->ask(AccountingRecordType::InstructorPayment, $one->instructorPayment);
                }
            }
        }

        return new Response($this->views->make($waiting ? 'admin.reimbursements.waiting' : 'admin.reimbursements.all', [
            'listed' => $listed,
            'bar' => $bar,
            'filtered' => $filters !== [],
            'kept' => [...$filters, ...($cursor === null ? [] : [ListDeclaration::CURSOR => $cursor])],
            'disabledTabs' => $this->tabs->disabled(),
            'books' => $books,
            'postings' => array_map(RecordPostings::answer(...), $askedPostings),
        ])->render());
    }
}
