<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Invoices;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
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
 * `GET /admin/invoices`: the Invoices page (docs/design.md PAY-5, ADM-1, listInvoices), the newest first,
 * drawn from what the list declares ({@see InvoiceList}): its address is read by the list's reader, which
 * keeps what the operation allows and drops the rest, and the API is asked with that, paged by its cursor.
 * Over the list stands the list's bar ({@see ListBars}): Views, with the built-in views and the saved views
 * of the report `invoiceList`; then the bar's one form, with Status, Type, Overdue and Created, sent by
 * its one Apply; then Clear all. The payer, which a
 * person's account page sets, has no pill: the page says it in a line, with a link that clears it. An
 * address the reader had to mend is answered with a redirect to the address as mended before anything is
 * read for the bar; a saved view's id the person is not listed is dropped once the bar is read. Each row's
 * link carries the list's address, so the invoice's page steps through it. A refusal of the list is the
 * refused page.
 */
final readonly class ListInvoices
{
    /**
     * @param  InvoiceList  $invoices  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private InvoiceList $invoices,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the page's cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $list = $this->lists->named(InvoiceList::ROUTE, InvoiceList::OPERATION);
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
        $invoices = $this->invoices->page($query);
        if ($invoices instanceof Refusal) {
            return $this->pages->refusedPage($invoices, 'listInvoices', 'Invoices');
        }
        $filters = $query->withoutPage();

        return new Response($this->views->make('admin.money.invoices.index', [
            'invoices' => $invoices,
            'bar' => $bar,
            'filtered' => $filters !== [],
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $filters,
        ])->render());
    }
}
