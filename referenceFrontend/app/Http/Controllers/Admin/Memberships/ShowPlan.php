<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/plans/{planId}`: one plan (docs/design.md MEM-3, readPlan), with the form that changes it
 * for a person who may manage plans, and the way to the people on it in the list of people (D238).
 */
final readonly class ShowPlan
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
     * @param  string  $planId  The plan's id, from the path.
     */
    public function __invoke(string $planId): Response
    {
        $plan = $this->api->readPlan($planId);
        if ($plan instanceof Refusal) {
            return $this->pages->refusedPage($plan, 'readPlan', 'Plan');
        }

        return new Response($this->views->make('admin.memberships.plan', [
            'plan' => $plan,
            'mayManage' => $this->access->holds(PermissionKey::MoneyPlanManage),
            'mayListPeople' => $this->access->holds(PermissionKey::MembersPersonList) && $this->access->holds(PermissionKey::MembersMembershipView),
        ])->render());
    }
}
