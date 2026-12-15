<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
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
 * `GET /admin/payments`: the Payments page (docs/design.md PAY-5, ADM-1, listPayments), the newest
 * first, drawn from what the list declares ({@see PaymentList}): its address is read by the list's
 * reader, and the API is asked with that, paged by its cursor. Over the list stands the list's bar
 * ({@see ListBars}): Views, with the saved views of the report `paymentList`, and Clear all. The page's header leads to the stuck charges and refunds ({@see ListStuckCharges},
 * {@see ListStuckRefunds}). The one filter is the payer, which the Billing tab of a person's page sets and the page
 * says in a line, with a link that clears it. An address the reader had to mend is answered with a
 * redirect to the address as mended before anything is read for the bar. A payment leads to its own page
 * with the list's address, so that page steps through the list. A refusal of the list is the refused page.
 */
final readonly class ListPayments
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  PaymentList  $payments  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private PaymentList $payments,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the payer and the page's cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(PaymentList::ROUTE, PaymentList::OPERATION);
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
            return new RedirectResponse($this->bars->url($list, $query, null), 303);
        }
        $payments = $this->payments->page($query);
        if ($payments instanceof Refusal) {
            return $this->pages->refusedPage($payments, 'listPayments', 'Payments');
        }

        return new Response($this->views->make('admin.money.payments.index', [
            'payments' => $payments,
            'bar' => $bar,
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $query->withoutPage(),
            'from' => $this->bars->from($list, $query),
        ])->render());
    }
}
