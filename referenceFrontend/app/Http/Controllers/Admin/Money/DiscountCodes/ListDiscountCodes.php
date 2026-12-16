<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Money\DiscountCodes;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\Money\OrganizationDays;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/discount-codes`: the Discount codes page (docs/design.md PAY-17, ADM-1, listDiscountCodes):
 * every code, ended ones included, the newest first, a page of the API's list at a time, as the list
 * declares itself ({@see DiscountCodeList}): the code, what it is, what it takes off and of which type of
 * line, its uses against its limit, its days, and its status today. Each row's code leads to its page with
 * the list's address, so that page steps through the list. New discount code leads to the new code's page,
 * and is drawn disabled for a person who may not make codes. An address the list's reader had to mend is
 * answered with a redirect to the address as mended. It makes one call.
 */
final readonly class ListDiscountCodes
{
    /** The page's title. */
    public const string TITLE = 'Discount codes';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  DiscountCodeList  $codes  The list's call to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's address, which each row carries.
     * @param  OrganizationDays  $days  Today.
     * @param  AdminResponses  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private DiscountCodeList $codes,
        private ListRegistry $lists,
        private ListBars $bars,
        private OrganizationDays $days,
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
        $list = $this->lists->named(DiscountCodeList::ROUTE, DiscountCodeList::OPERATION);
        $query = ListReader::read($list, $request->query->all());
        $mended = $this->bars->mended($list, $request->query->all(), $query, null);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $codes = $this->codes->page($query);
        if ($codes instanceof Refusal) {
            return $this->pages->refusedPage($codes, 'listDiscountCodes', self::TITLE);
        }

        return new Response($this->views->make('admin.money.discountCodes.index', [
            'codes' => $codes,
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'from' => $this->bars->from($list, $query),
            'today' => $this->days->today(),
        ])->render());
    }
}
