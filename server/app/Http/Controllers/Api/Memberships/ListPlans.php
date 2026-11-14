<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Memberships;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Memberships\Plan;
use App\Services\Memberships\PlanService;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List the plans (docs/design.md MEM-3), the oldest first.
 *
 * Every plan made, those the public cannot buy among them: a plan is never removed.
 */
final readonly class ListPlans
{
    /**
     * @param  PlanService  $plans  The plans.
     */
    public function __construct(private PlanService $plans) {}

    /**
     * One page of the plans.
     *
     * @param  PagedListRequest  $request  The page.
     * @return Page<Plan>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request): Page|Refusal
    {
        $page = $this->plans->page($request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new Page(array_map(Plan::of(...), $page->items), $page->nextCursor);
    }
}
