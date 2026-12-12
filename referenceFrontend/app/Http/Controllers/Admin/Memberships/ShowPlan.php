<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\OpenedFrom;
use App\Support\Admin\Lists\Stepping;
use App\Support\Admin\Lists\Steps;
use App\Support\Admin\RecordTags;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/plans/{planId}`: one plan's page, which is its form (docs/design.md MEM-3, ACC-16, ADM-1, D317,
 * readPlan), under its head. Opened from the list of plans, its head steps through that list ({@see Stepping},
 * with readPlanNeighbors asked in the round after the plan is given) and Back leads to the list as it was
 * paged; opened any other way, Back alone leads to the list, "Back to Plans". Every press of the page that
 * comes back to it carries the list's address ({@see OpenedFrom::kept()}), so a press keeps its stepping.
 *
 * Its fields stand open and filled in, in three sections, which the head's Save sends in one call
 * ({@see ChangePlan}): Details, its name and description, its price and how often it renews, how many it
 * covers, its grace period, and whether an admin approves each new membership and anyone may join on it;
 * Areas, a tick for each area it may grant ({@see PlanAreaChoices}); and Hours, its weekly hours (ACC-16).
 * What the form draws is {@see PlanScreen::drawn()}'s: a list of areas refused or not read closes the group Areas
 * alone, with the refusal in it, and the rest of the page draws. Which group is open is {@see PlanScreen::fieldsOpen()}'s: every field and Save are drawn disabled with the
 * kit's sentence for a person who may not change a plan, and Areas, whose ticks the list of areas gives, for a
 * person who may not list the areas. The plan has no act of its own and no attached record. Beside its
 * details stand, as text, the way to the people on it, in the list of people (D238), and when it was last
 * changed. Drawn after a refusal of Save, the form holds what was typed and the tag it was sent with.
 */
final readonly class ShowPlan
{
    /** The id of the page's form, which the head's Save sends. */
    public const string FORM_ID = 'planForm';

    /** The part that holds the form. */
    public const string FORM_PART = 'planDetails';

    /**
     * The parts Save and Discard redraw (public/assets/parts.js): the head, whose title is the plan's name,
     * and the part that holds the form, drawn again from the plan as it stands with its new version tag.
     */
    public const string DETAILS = 'planHead '.self::FORM_PART;

    /** What Back says where the page was not opened from the list. */
    public const string BACK_TO = 'Plans';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together, for the plan's neighbors.
     * @param  PlanScreen  $screen  Which groups of the form are open to the person.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  Stepping  $stepping  The way to step through the list the page was opened from.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private PlanScreen $screen,
        private AdminResponses $pages,
        private Stepping $stepping,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's address and what the last sending of the form left.
     * @param  string  $planId  The plan's id, from the path.
     */
    public function __invoke(Request $request, string $planId): Response
    {
        $this->access->token();
        $plan = $this->pool->readPlan($planId)->answer();
        if ($plan instanceof Refusal) {
            return $this->pages->refusedPage($plan, 'readPlan', 'Plan');
        }
        // The neighbors are read once the plan is given.
        $steps = $this->stepping->ask($request, PlanList::ROUTE, PlanList::OPERATION, $planId, 'admin.plans.show', 'planId');
        if ($steps !== null) {
            $this->pool->send();
        }
        $drawn = $this->screen->drawn($plan);

        return new Response($this->views->make('admin.memberships.plan', [
            'plan' => $plan,
            'steps' => $this->stepping->drawn($steps) ?? Steps::backAlone($this->urls->route(PlanList::ROUTE), self::BACK_TO),
            'kept' => OpenedFrom::kept($request),
            'etag' => RecordTags::forForm($request, CreatePlan::FORM, $plan->etag),
            ...$drawn,
            'saveWhyOff' => $drawn['open']['plan'] ? null : NoPermission::WORDS,
            'idempotencyKey' => null,
        ])->render());
    }
}
