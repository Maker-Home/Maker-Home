<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Invoices;

use App\ApiClient\ApiClient;
use App\ApiClient\Decode;
use App\ApiClient\Refusal;
use App\ApiClient\SavedView;
use App\Http\Controllers\Admin\Reports\ListViews;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/invoices`: the Invoices page (docs/design.md PAY-5, ADM-1, listInvoices), the newest first,
 * a page of the API's list at a time, with the operation's own filters: where an invoice stands, its
 * type, whether it is overdue and the days it was raised in, and the payer, which a person's account page
 * sets ({@see InvoiceFilters}). Each row leads to the invoice's page and carries the list's address, so
 * that page steps to the invoice before and after in this list (R526). It makes one call. Its header
 * offers Saved views and Export of the report `invoiceList` ({@see REPORT}), which takes the same filters
 * by the same names: a day of the page is the moment it begins in the report, and overdue is true or false.
 * Opened with one of the caller's views of it ({@see ListViews::VIEW}), it reads the view and goes to the
 * list with the view's filters.
 */
final readonly class ListInvoices
{
    /** The report that takes this list's filters. */
    public const string REPORT = 'invoiceList';

    /** The filters that are a day on the page and a moment in the report. */
    private const array DAYS = ['raisedFrom', 'raisedBefore'];

    /** Overdue, as the page writes it and as the report takes it. */
    private const array OVERDUE = ['yes' => 'true', 'no' => 'false'];

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  The organization's time zone, which a day of the filters is in.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  ListViews  $listViews  The saved view the list is opened with.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private AdminAnswers $pages,
        private ListViews $listViews,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the page's cursor.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $view = $this->listViews->opened($request, self::REPORT, 'Invoices');
        if ($view instanceof Response) {
            return $view;
        }
        if ($view instanceof SavedView) {
            return new RedirectResponse(InvoiceFilters::fromQuery($this->ofReport($view->parameters))->address(), 303);
        }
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
            'reportFilters' => $this->forReport($filters),
        ])->render());
    }

    /**
     * The list's filters as the report takes them.
     *
     * @param  InvoiceFilters  $filters  The list's filters.
     * @return array<string, string>
     */
    private function forReport(InvoiceFilters $filters): array
    {
        $given = $filters->query();
        foreach (self::DAYS as $name) {
            $moment = InvoiceFilters::moment($given[$name] ?? null, $this->time->zone());
            if ($moment !== null) {
                $given[$name] = Decode::moment($moment);
            }
        }
        if (isset($given['overdue'])) {
            $given['overdue'] = self::OVERDUE[$given['overdue']];
        }

        return $given;
    }

    /**
     * A view's filters, as the report takes them, written as this list's query: a moment is the day it
     * falls on in the organization's time zone.
     *
     * @param  array<string, string>  $parameters  The view's parameters.
     * @return array<string, string>
     */
    private function ofReport(array $parameters): array
    {
        $query = $parameters;
        foreach (self::DAYS as $name) {
            $moment = isset($parameters[$name]) ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::ATOM, $parameters[$name]) : false;
            unset($query[$name]);
            if ($moment !== false) {
                $query[$name] = $moment->setTimezone($this->time->zone())->format('Y-m-d');
            }
        }
        $overdue = array_search($parameters['overdue'] ?? null, self::OVERDUE, true);
        unset($query['overdue']);
        if (is_string($overdue)) {
            $query['overdue'] = $overdue;
        }

        return $query;
    }
}
