<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Memberships\Plan;
use App\Services\Memberships\PlanAnswers;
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
     * @param  PermissionAnswer  $permissions  Whether the caller sees every plan.
     * @param  PlanAnswers  $answers  The plans' answers.
     */
    public function __construct(
        private PlanService $plans,
        private PermissionAnswer $permissions,
        private PlanAnswers $answers,
    ) {}

    /**
     * One page of the plans.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<Plan>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        $everyPlan = $this->permissions->forOperation(Caller::of($request), Permission::MembersPlanView) === true;
        $page = $this->plans->page($request->page(), ! $everyPlan);
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page($this->answers->page($page->items), $page->nextCursor);
    }
}
