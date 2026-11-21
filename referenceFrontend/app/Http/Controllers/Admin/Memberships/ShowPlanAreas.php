<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\HardwareLocationType;
use App\ApiClient\Plan;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\Places;
use App\Support\Admin\AreaTree;
use App\Support\Admin\PlaceShown;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/plans/{planId}/areas/edit`: Edit areas, from the Areas card on a plan's page
 * (docs/design.md MEM-3, ACC-16): the plan (readPlan) and a tick for each area listAreas gives the person,
 * drawn as their tree. A retired area is offered only where the plan grants it, ticked and marked so, so
 * that a save, which sends the list whole, keeps it; an area the plan grants that the list does not give
 * is drawn after the tree by the name the plan's answer gives it, ticked. The form carries the plan's
 * version tag as this view read it ({@see RecordTags}). A form's own page: the plan's page opens it in a
 * modal.
 */
final readonly class ShowPlanAreas
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  Places  $places  The areas.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private Places $places,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $planId  The plan's id, from the path.
     */
    public function __invoke(Request $request, string $planId): Response
    {
        $plan = $this->api->readPlan($planId);
        if ($plan instanceof Refusal) {
            return $this->pages->refusedPage($plan, 'readPlan', 'Edit areas');
        }
        $areas = $this->places->all(HardwareLocationType::Area);
        if ($areas instanceof Refusal) {
            return $this->pages->refusedPage($areas, 'listAreas', 'Edit areas');
        }

        return new Response($this->views->make('admin.memberships.areasForm', [
            'plan' => $plan,
            'choices' => self::choices($plan, $areas),
            'etag' => RecordTags::forForm($request, SetPlanAreas::FORM, $plan->etag),
        ])->render());
    }

    /**
     * The areas to tick, as their tree: those not retired, and those retired that the plan grants; then
     * those the plan grants that the list did not give.
     *
     * @param  Plan  $plan  The plan, as read.
     * @param  list<PlaceShown>  $areas  The areas the person may see.
     * @return list<array{id: string, name: string, depth: int, retired: bool}>
     */
    private static function choices(Plan $plan, array $areas): array
    {
        $granted = [];
        foreach ($plan->areas as $area) {
            $granted[$area->id] = $area->name;
        }
        $rows = [];
        foreach (AreaTree::of($areas)->rows as ['area' => $area, 'depth' => $depth]) {
            if (! $area->retired || isset($granted[$area->id])) {
                $rows[$area->id] = ['id' => $area->id, 'name' => $area->name, 'depth' => $depth, 'retired' => $area->retired];
            }
        }
        foreach ($granted as $id => $name) {
            $rows[$id] ??= ['id' => $id, 'name' => $name, 'depth' => 0, 'retired' => false];
        }

        return array_values($rows);
    }
}
