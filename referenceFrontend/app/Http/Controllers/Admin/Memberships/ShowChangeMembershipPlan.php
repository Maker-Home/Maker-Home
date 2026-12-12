<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiPool;
use App\ApiClient\Plan;
use App\ApiClient\Refusal;
use App\Http\Controllers\Portal\Membership\ShowChangePlan;
use App\Services\Admin\AdminResponses;
use App\Services\Api\RefusalsForPeople;
use App\Support\Portal\MembershipChoices;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /admin/memberships/{membershipId}/plan`: Change plan for a member (docs/design.md MEM-7,
 * `readMembership`, `listPlans`): the plans the admin may move the membership to, which for one who may assign
 * memberships are every plan, the plan it is on left out, each with its price, how many it covers and whether
 * the public can buy it. Each leads to its review ({@see ShowReviewMembershipPlanChange}). A membership whose
 * plan cannot be changed now leads back to its page.
 */
final readonly class ShowChangeMembershipPlan
{
    /** The page's title. */
    public const string TITLE = 'Change plan';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  UrlGenerator  $urls  The membership's page.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private AdminResponses $pages,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $membershipId  The membership's id, from the path.
     */
    public function __invoke(string $membershipId): Response|RedirectResponse
    {
        $membership = $this->pool->readMembership($membershipId)->answer();
        if ($membership instanceof Refusal) {
            return $this->pages->refusedPage($membership, 'readMembership', self::TITLE);
        }
        if (! MembershipChoices::mayChangePlan($membership)) {
            return new RedirectResponse($this->urls->route('admin.memberships.show', ['membershipId' => $membershipId]), 303);
        }
        $plans = $this->pool->listPlans()->answer();
        $all = $plans instanceof Refusal ? [] : $plans->items;

        return new Response($this->views->make('admin.memberships.changePlan', [
            'membership' => $membership,
            'plans' => array_values(array_filter($all, static fn (Plan $plan): bool => $plan->id !== $membership->plan->id)),
            'upgrades' => ShowChangePlan::upgrades($all, $membership->plan->id),
            'refused' => $plans instanceof Refusal ? $this->refusals->forPerson($plans, 'listPlans') : null,
        ])->render());
    }
}
