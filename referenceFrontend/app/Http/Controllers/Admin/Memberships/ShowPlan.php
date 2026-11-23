<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\SeveralCallSave;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/plans/{planId}`: one plan (docs/design.md MEM-3, readPlan), with the way to the people on it
 * in the list of people (D238), and its one Edit, the form that changes it, for a person who may manage
 * plans: its own fields, then the group Areas, a tick for each area offered ({@see PlanAreaChoices}), and the
 * group Hours (ACC-16), saved by one Save ({@see ChangePlan}). Areas is drawn disabled with the kit's
 * sentence for a person who may not see areas, whose list it offers, and is then never sent; the whole
 * form for one who may not manage plans. Beside the form, the Areas card and the Hours card say what the
 * plan grants as it stands. After a later call of the save was refused, the form says that the other
 * changes were saved ({@see SeveralCallSave}). The save acts in place ({@see self::PLAN}).
 *
 * The page has no other form: its areas and hours are fields of the plan and are set in its Edit.
 */
final readonly class ShowPlan
{
    /**
     * The parts a save of the plan redraws (public/assets/parts.js): the form's card, with a refusal and
     * what was typed, the header, which names the plan and its price, the summary, and the Areas and Hours
     * cards.
     */
    public const string PLAN = 'planEdit planHead planSummary planAreas planHours';

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     * @param  PlanAreaChoices  $areaChoices  The areas the group Areas offers.
     * @param  AdminFeedback  $feedback  Whether the other changes were saved before a later call was refused.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private Factory $views,
        private PlanAreaChoices $areaChoices,
        private AdminFeedback $feedback,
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
        $areaChoices = $this->access->holds(PermissionKey::MoneyPlanManage) && $this->access->holds(PermissionKey::AccessAreaView)
            ? $this->areaChoices->around($plan) : PlanAreaChoices::grantedOnly($plan);
        if ($areaChoices instanceof Refusal) {
            return $this->pages->refusedPage($areaChoices, 'listAreas', 'Plan');
        }

        return new Response($this->views->make('admin.memberships.plan', [
            'plan' => $plan,
            'mayManage' => $this->access->holds(PermissionKey::MoneyPlanManage),
            'mayViewAreas' => $this->access->holds(PermissionKey::AccessAreaView),
            'areaChoices' => $areaChoices,
            'othersSaved' => SeveralCallSave::othersSaved($this->feedback),
            'mayListPeople' => $this->access->holds(PermissionKey::MembersPersonList) && $this->access->holds(PermissionKey::MembersMembershipView),
        ])->render());
    }
}
