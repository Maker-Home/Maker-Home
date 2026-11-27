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
 * `GET /admin/plans/{planId}`: one plan (docs/design.md MEM-3, readPlan), read-only, with the way to the
 * people on it in the list of people (D238), its summary, and the Areas card and the Hours card, which say
 * what the plan grants as it stands; and Edit, drawn disabled for a person who may not manage plans, which
 * opens its one form in a modal. `GET /admin/plans/{planId}/edit` ({@see ShowPlanForm}) is that form's own page:
 * its own fields, then the group Areas, a tick for each area offered ({@see PlanAreaChoices}), and the
 * group Hours (ACC-16), saved by one Save ({@see ChangePlan}). Areas is drawn disabled with the kit's
 * sentence for a person who may not see areas, whose list it offers, and is then never sent. The save,
 * one call, redraws the page's parts ({@see self::PLAN}).
 *
 * The page has no other form: its areas and hours are fields of the plan and are set in its Edit.
 */
final readonly class ShowPlan
{
    /**
     * The parts a save of the plan redraws (public/assets/parts.js): the header, which names the plan and
     * its price, the summary, and the Areas and Hours cards.
     */
    public const string PLAN = 'planHead planSummary planAreas planHours';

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
            'mayOpenAreas' => $this->access->mayCall('readArea'),
        ])->render());
    }
}
