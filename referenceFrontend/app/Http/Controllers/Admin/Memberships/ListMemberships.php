<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\ListMembershipsSort;
use App\ApiClient\PermissionKey;
use App\ApiClient\PlanList;
use App\ApiClient\Refusal;
use App\ApiClient\Standing;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

/**
 * `GET /admin/memberships`: every membership (docs/design.md ADM-1, MEM-6, listMemberships), filtered
 * by plan, standing or household and sorted as the operation allows, paged by the API's cursor. Its
 * standing is derived by the API when the list is asked for. The plans to filter by are the API's,
 * asked only of a person who may see plans.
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
    public function __invoke(Request $request): View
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
        $sort = is_string($sort) ? ListMembershipsSort::tryFrom($sort) : null;
        if ($sort !== null) {
            $filters['sort'] = $sort->value;
        }
        $memberships = $this->api->listMemberships($filters['planId'] ?? null, $standing, $filters['householdId'] ?? null, $sort, $filters['cursor'] ?? null);
        $plans = $this->access->holds(PermissionKey::MembersPlanView) ? $this->api->listPlans(null, self::PLANS) : null;

        return $this->views->make('admin.memberships.index', [
            'memberships' => $memberships instanceof Refusal ? null : $memberships,
            'refusal' => $memberships instanceof Refusal ? $this->refusals->forPerson($memberships, 'listMemberships') : null,
            'plans' => $plans instanceof PlanList ? $plans->items : [],
            'filters' => $filters,
        ]);
    }
}
