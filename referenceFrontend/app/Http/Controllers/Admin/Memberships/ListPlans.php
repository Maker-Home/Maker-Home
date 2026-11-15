<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/plans`: the plans (docs/design.md MEM-3, listPlans), paged by the API's cursor, with a way
 * to make one for a person who may manage plans, and the way back to the memberships for a person who
 * may list them.
 */
final readonly class ListPlans
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $cursor = $request->query('cursor');
        $cursor = is_string($cursor) && $cursor !== '' ? $cursor : null;
        $plans = $this->api->listPlans($cursor);
        if ($plans instanceof Refusal) {
            return $this->pages->refusedPage($plans, 'listPlans', 'Plans');
        }

        return new Response($this->views->make('admin.memberships.plans', [
            'plans' => $plans,
            'cursor' => $cursor,
            'mayManage' => $this->access->holds(PermissionKey::MoneyPlanManage),
            'mayListMemberships' => $this->access->holds(PermissionKey::MembersMembershipList),
        ])->render());
    }
}
