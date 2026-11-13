<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\PlanList;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminPages;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/memberships/new?personId=`: the form that assigns a person a sponsored, scholarship or
 * volunteer membership (docs/design.md MEM-11), with a reason and an end date where there is one. It is
 * opened from the person's page, which names them; the plans to choose from are the API's (listPlans).
 */
final readonly class ShowAssignMembership
{
    /** The most plans offered: the largest page the API gives. */
    private const int PLANS = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminPages  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  Makes the plans' refusal fit to show.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminPages $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the person's id in its query.
     */
    public function __invoke(Request $request): Response
    {
        $personId = $request->query('personId');
        if (! is_string($personId) || $personId === '') {
            return new Response($this->views->make('admin.memberships.assign', ['person' => null, 'plans' => [], 'plansRefusal' => null])->render());
        }
        $person = $this->api->readPerson($personId);
        if ($person instanceof Refusal) {
            return $this->pages->refused($person, 'readPerson', 'Assign a membership');
        }
        $plans = $this->api->listPlans(null, self::PLANS);

        return new Response($this->views->make('admin.memberships.assign', [
            'person' => $person,
            'plans' => $plans instanceof PlanList ? $plans->items : [],
            'plansRefusal' => $plans instanceof Refusal ? $this->refusals->forPerson($plans, 'listPlans') : null,
        ])->render());
    }
}
