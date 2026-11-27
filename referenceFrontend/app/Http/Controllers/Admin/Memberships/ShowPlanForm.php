<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/plans/{planId}/edit`: the one form that changes a plan (docs/design.md MEM-3, readPlan), a
 * form's own page that Edit on the plan's page ({@see ShowPlan}) opens in a modal: its own fields, then the
 * group Areas, a tick for each area offered ({@see PlanAreaChoices}), drawn disabled with the kit's sentence
 * for a person who may not see areas, and the group Hours (ACC-16), saved by one Save ({@see ChangePlan}).
 */
final readonly class ShowPlanForm
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     * @param  PlanAreaChoices  $areaChoices  The areas the group Areas offers.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
        private PlanAreaChoices $areaChoices,
    ) {}

    /**
     * The form that changes the plan, a form's own page that Edit opens in a modal: the plan's fields and
     * the groups Areas, with the areas it may offer, and Hours.
     *
     * @param  string  $planId  The plan's id, from the path.
     */
    public function __invoke(string $planId): Response
    {
        $plan = $this->api->readPlan($planId);
        if ($plan instanceof Refusal) {
            return $this->pages->refusedPage($plan, 'readPlan', 'Edit the plan');
        }
        $areaChoices = $this->access->mayCall('listAreas') ? $this->areaChoices->around($plan) : PlanAreaChoices::grantedOnly($plan);
        if ($areaChoices instanceof Refusal) {
            return $this->pages->refusedPage($areaChoices, 'listAreas', 'Edit the plan');
        }

        return new Response($this->views->make('admin.memberships.planEdit', [
            'plan' => $plan,
            'mayViewAreas' => $this->access->mayCall('listAreas'),
            'areaChoices' => $areaChoices,
        ])->render());
    }
}
