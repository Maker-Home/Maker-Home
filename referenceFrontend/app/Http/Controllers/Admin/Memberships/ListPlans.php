<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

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
 * `GET /admin/plans`: the plans (docs/design.md MEM-3, ADM-1, listPlans), the oldest first, a page of the API's
 * list at a time, as the list declares itself ({@see PlanList}). Each row's name leads to the plan's page with
 * the list's address, so that page steps through the list. New plan leads to the new plan's page, and is
 * drawn disabled for a person who may not make one; the page leads back to the list of people for a person
 * who may list them. An address the list's reader had to mend is answered with a redirect to the address as
 * mended. It makes one call.
 */
final readonly class ListPlans
{
    /** The page's title. */
    public const string TITLE = 'Plans';

    /**
     * @param  PlanList  $plans  The list's call to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's address, which each row carries.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private PlanList $plans,
        private ListRegistry $lists,
        private ListBars $bars,
        private CurrentPerson $access,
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
        $list = $this->lists->named(PlanList::ROUTE, PlanList::OPERATION);
        $query = ListReader::read($list, $request->query->all());
        $mended = $this->bars->mended($list, $request->query->all(), $query, null);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $plans = $this->plans->page($query);
        if ($plans instanceof Refusal) {
            return $this->pages->refusedPage($plans, 'listPlans', self::TITLE);
        }

        return new Response($this->views->make('admin.memberships.plans', [
            'plans' => $plans,
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'from' => $this->bars->from($list, $query),
            'mayListPeople' => $this->access->mayCall('listPeople'),
        ])->render());
    }
}
