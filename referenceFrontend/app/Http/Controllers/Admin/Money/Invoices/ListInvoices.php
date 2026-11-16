<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Invoices;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/invoices`: the Invoices page (docs/design.md PAY-5, ADM-1, listInvoices), the newest first,
 * a page of the API's list at a time, with the operation's own filters: where an invoice stands, its
 * type, whether it is overdue and the days it was raised in, and the payer, which a person's account page
 * sets ({@see InvoiceFilters}). Each row leads to the invoice's page and carries the list's address, so
 * that page steps to the invoice before and after in this list (R526). It makes one call.
 */
final readonly class ListInvoices
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  The organization's time zone, which a day of the filters is in.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the page's cursor.
     */
    public function __invoke(Request $request): Response
    {
        $filters = InvoiceFilters::fromQuery($request->query->all());
        $zone = $this->time->zone();
        $invoices = $this->api->listInvoices($filters->personId, $filters->type, $filters->state, InvoiceFilters::moment($filters->raisedFrom, $zone),
            InvoiceFilters::moment($filters->raisedBefore, $zone), $filters->overdue, $filters->cursor);
        if ($invoices instanceof Refusal) {
            return $this->pages->refusedPage($invoices, 'listInvoices', 'Invoices');
        }

        return new Response($this->views->make('admin.money.invoices.index', [
            'invoices' => $invoices,
            'filters' => $filters,
        ])->render());
    }
}
