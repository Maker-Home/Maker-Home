<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\Payments;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/charges/stuck`: the Stuck charges page (docs/design.md PAY-16, ADM-1,
 * listCharges with `stuck=true`): each charge sent or pending at its payment company past the age the
 * server counts, the newest first, a page of the API's list at a time, as the list declares itself
 * ({@see StuckChargeList}). Each leads to its own page with the list's address, so that page steps through
 * the list, where it is settled by hand ({@see ShowCharge}). The Payments page leads here. An address
 * the list's reader had to mend is answered with a redirect to the address as mended. It makes one call.
 */
final readonly class ListStuckCharges
{
    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  StuckChargeList  $charges  The list's call to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's address, which each row carries.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private StuckChargeList $charges,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminResponses $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the page's cursor.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(StuckChargeList::ROUTE, StuckChargeList::OPERATION);
        $query = ListReader::read($list, $request->query->all());
        $mended = $this->bars->mended($list, $request->query->all(), $query, null);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $charges = $this->charges->page($query);
        if ($charges instanceof Refusal) {
            return $this->pages->refusedPage($charges, 'listCharges', 'Stuck charges');
        }

        return new Response($this->views->make('admin.money.payments.stuckCharges', [
            'charges' => $charges,
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'from' => $this->bars->from($list, $query),
        ])->render());
    }
}
