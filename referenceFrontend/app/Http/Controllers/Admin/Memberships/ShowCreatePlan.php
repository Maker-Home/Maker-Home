<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/plans/new`: the form for a new plan (docs/design.md MEM-3, ACC-16): its own fields, then the
 * group Areas, a tick for each area the person may see ({@see PlanAreaChoices}), and the group Hours, all
 * made by one Save ({@see CreatePlan}). Areas is drawn disabled with the kit's sentence for a person who may
 * not see areas, and a new plan then grants every area. Whether the person may make a plan is the API's
 * answer when the form is sent. The form carries an idempotency key ({@see IdempotencyKeys}), the one it last
 * sent where that sending's outcome is not known, so a second press makes no second plan (API-4).
 */
final readonly class ShowCreatePlan
{
    /**
     * @param  Factory  $views  Blade.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  CurrentPerson  $access  Whether the person may see areas.
     * @param  PlanAreaChoices  $areaChoices  The areas the group Areas offers.
     * @param  AdminAnswers  $pages  The page when the API refuses the list of areas.
     */
    public function __construct(
        private Factory $views,
        private IdempotencyKeys $keys,
        private CurrentPerson $access,
        private PlanAreaChoices $areaChoices,
        private AdminAnswers $pages,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     */
    public function __invoke(Request $request): Response
    {
        $areaChoices = $this->access->holds(PermissionKey::AccessAreaView) ? $this->areaChoices->around(null) : [];
        if ($areaChoices instanceof Refusal) {
            return $this->pages->refusedPage($areaChoices, 'listAreas', 'New plan');
        }

        return new Response($this->views->make('admin.memberships.planCreate', [
            'idempotencyKey' => $this->keys->forForm($request, CreatePlan::FORM),
            'mayViewAreas' => $this->access->holds(PermissionKey::AccessAreaView),
            'areaChoices' => $areaChoices,
        ])->render());
    }
}
