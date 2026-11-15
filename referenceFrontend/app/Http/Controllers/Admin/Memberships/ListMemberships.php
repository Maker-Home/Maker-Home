<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\MembershipSort;
use App\ApiClient\PermissionKey;
use App\ApiClient\PlanList;
use App\ApiClient\Refusal;
use App\ApiClient\Standing;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/memberships`: every membership (docs/design.md ADM-1, MEM-6, listMemberships), filtered
 * by plan, standing or household and sorted as the operation allows, paged by the API's cursor. Its
 * standing is derived by the API when the list is asked for. The plans to filter by are the API's,
 * asked only of a person who may see plans, who is also led to the plans from here; a person who may
 * manage plans is offered a new one, so a plan is one press from the memberships. A refusal is shown above the list in the API's words, on a
 * page answered with the status that refusal has on every screen ({@see AdminAnswers::statusOf()}).
 */
final readonly class ListMemberships
{
    /** The most plans offered to filter by: the largest page the API gives. */
    private const int PLANS = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  RefusalsForPeople  $refusals  Makes a refusal fit to show.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters, the sort and the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $filters = [];
        foreach (['planId', 'householdId', 'cursor'] as $name) {
            $value = $request->query($name);
            if (is_string($value) && $value !== '') {
                $filters[$name] = $value;
            }
        }
        $standing = $request->query('standing');
        $standing = is_string($standing) ? Standing::tryFrom($standing) : null;
        if ($standing !== null) {
            $filters['standing'] = $standing->value;
        }
        $sort = $request->query('sort');
        $sort = is_string($sort) ? MembershipSort::tryFrom($sort) : null;
        if ($sort !== null) {
            $filters['sort'] = $sort->value;
        }
        $memberships = $this->api->listMemberships(
            planId: $filters['planId'] ?? null,
            standing: $standing,
            householdId: $filters['householdId'] ?? null,
            sort: $sort,
            cursor: $filters['cursor'] ?? null,
        );
        $mayViewPlans = $this->access->holds(PermissionKey::MembersPlanView);
        $plans = $mayViewPlans ? $this->api->listPlans(limit: self::PLANS) : null;
        $refusal = $memberships instanceof Refusal ? $this->refusals->forPerson($memberships, 'listMemberships') : null;

        return new Response($this->views->make('admin.memberships.index', [
            'memberships' => $memberships instanceof Refusal ? null : $memberships,
            'refusal' => $refusal,
            'plans' => $plans instanceof PlanList ? $plans->items : [],
            'filters' => $filters,
            'mayViewPlans' => $mayViewPlans,
            'mayManagePlans' => $this->access->holds(PermissionKey::MoneyPlanManage),
        ])->render(), $refusal === null ? 200 : AdminAnswers::statusOf($refusal));
    }
}
