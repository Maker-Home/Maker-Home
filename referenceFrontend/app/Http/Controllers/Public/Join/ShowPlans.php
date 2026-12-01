<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\ApiPool;
use App\ApiClient\Plan;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;

/**
 * `GET /join`: the first page of joining online (docs/design.md MEM-4), open to anyone: the plans the
 * public can buy, as `listPlans` gives them to the caller, each with what it costs, how often, how
 * many people it covers and what it is, and a button that chooses it, under the organization's name and
 * a line that names signing among the steps only where joining asks an agreement. A plan that needs an admin's approval is shown
 * with a sentence that says how to apply, and no button, since it is not joined online yet. A plan the
 * public cannot buy, which only an admin is given, is not drawn. Where the plans cannot be read, the API's
 * refusal is drawn in its own words. A member's referral link (`/join?referral=CODE`) carries its code on to
 * each plan's button while the organization offers referrals ({@see JoinReferral}); otherwise it is dropped.
 */
final readonly class ShowPlans
{
    /** The page's title. */
    public const string TITLE = 'Become a member';

    /** The line under the title where joining asks an agreement. */
    public const string LEAD_SIGNING = 'Choose a plan, give your details, sign and pay. You are a member as soon as you have paid.';

    /** The line under the title where joining asks no agreement. */
    public const string LEAD = 'Choose a plan, give your details and pay. You are a member as soon as you have paid.';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  OrganizationTime  $organization  The organization's name, for the public layout, and its time zone.
     * @param  JoiningAgreements  $agreements  Whether joining asks an agreement.
     * @param  ClockInterface  $clock  Today.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private RefusalsForPeople $refusals,
        private OrganizationTime $organization,
        private JoiningAgreements $agreements,
        private ClockInterface $clock,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the referral code its address may carry.
     */
    public function __invoke(Request $request): Response
    {
        $plans = $this->pool->listPlans()->answer();

        return new Response($this->views->make('public.join.plans', [
            'organizationName' => $this->organization->name(),
            'asksAgreements' => JoinSteps::asksAgreements($this->agreements, $this->organization, $this->clock),
            'plans' => $plans instanceof Refusal ? [] : array_values(array_filter($plans->items, static fn (Plan $plan): bool => $plan->publicCanBuy)),
            'refusal' => $plans instanceof Refusal ? $this->refusals->forPerson($plans, 'listPlans') : null,
            'referralCode' => JoinReferral::fromAddress($request, $this->organization),
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
