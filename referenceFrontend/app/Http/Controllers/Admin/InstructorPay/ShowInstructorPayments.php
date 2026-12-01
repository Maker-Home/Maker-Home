<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\InstructorPay;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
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
 * `GET /admin/instructorPay/paid`: the Paid tab of the treasurer's page of instructor pay (docs/design.md
 * INS-6, ADM-1, listInstructorPayments): the payments recorded, voided ones among them, the latest day paid
 * first, a page at a time by the API's cursor. It is drawn from what its list declares ({@see PaidList}):
 * its address is read by the list's reader, and over the payments stands the list's bar ({@see ListBars})
 * with Instructor and Paid, sent by its Apply, then Clear all; an instructor's link in a row sets
 * Instructor. An address the reader had to mend is answered with a redirect to the address as mended. A
 * row opens its payment in a modal. Void, on a payment that stands, is drawn for a person who may manage
 * instructor pay, and disabled for one who may not.
 */
final readonly class ShowInstructorPayments
{
    /** The query field of the instructor filter. */
    public const string INSTRUCTOR = PaidList::INSTRUCTOR;

    /**
     * @param  PaidList  $payments  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  InstructorPayTabs  $tabs  The tabs the person may not open.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private PaidList $payments,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminAnswers $pages,
        private InstructorPayTabs $tabs,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $unopened = $this->pages->unlessRoleGives('listInstructorPayments', InstructorPayTabs::TITLE);
        if ($unopened !== null) {
            return $unopened;
        }
        $list = $this->lists->named(PaidList::ROUTE, PaidList::OPERATION);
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
        $listed = $this->payments->page($query);
        if ($listed instanceof Refusal) {
            return $this->pages->refusedPage($listed, 'listInstructorPayments', InstructorPayTabs::TITLE);
        }
        $filters = $query->withoutPage();
        $cursor = $query->get(ListDeclaration::CURSOR);

        return new Response($this->views->make('admin.instructorPay.paid', [
            'listed' => $listed,
            'bar' => $bar,
            'filtered' => $filters !== [],
            'kept' => [...$filters, ...($cursor === null ? [] : [ListDeclaration::CURSOR => $cursor])],
            'disabledTabs' => $this->tabs->disabled(),
        ])->render());
    }
}
