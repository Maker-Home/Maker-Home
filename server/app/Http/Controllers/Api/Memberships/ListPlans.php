<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Memberships\Plan;
use App\Services\Memberships\PlanListVisibility;
use App\Services\Memberships\PlanResources;
use App\Services\Memberships\PlanService;
use App\Support\Api\Caller;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the plans (docs/design.md MEM-3, MEM-4, R581), the oldest first: the admins' plans page lists them
 * all, and the join form lists those a visitor may join.
 *
 * Anyone may call it. A caller who holds `members.plan.view` is given every plan made, those the public
 * cannot buy among them, since a plan is never removed. Any other caller is given, in the same shape, the
 * plans joined online, which the public can buy and which need no approval, and no other. The price of a
 * plan's first term is `quotePrice`'s to answer.
 */
final readonly class ListPlans
{
    /**
     * @param  PlanService  $plans  The plans.
     * @param  PlanListVisibility  $visibility  Whether the caller sees every plan.
     * @param  PlanResources  $resources  The plans' answers.
     */
    public function __construct(
        private PlanService $plans,
        private PlanListVisibility $visibility,
        private PlanResources $resources,
    ) {}

    /**
     * One page of the plans.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<Plan>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        $page = $this->plans->page($request->page(), ! $this->visibility->everyPlan(Caller::of($request)));
        if ($page instanceof Refusal) {
            return $page;
        }

        return $page->withItems($this->resources->page($page->items));
    }
}
