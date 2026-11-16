<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Join;

use App\ApiClient\ApiClient;
use App\ApiClient\Plan;
use App\ApiClient\Refusal;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /join`: the first page of joining online (docs/design.md MEM-4), open to anyone: the plans the
 * public can buy, as `listPlans` gives them to the caller, each with what it costs, how often, how
 * many people it covers and what it is, and a button that chooses it, under the organization's name. A plan that needs an admin's approval is shown
 * with a sentence that says how to apply, and no button, since it is not joined online yet. A plan the
 * public cannot buy, which only an admin is given, is not drawn. Where the plans cannot be read, the API's
 * refusal is drawn in its own words.
 */
final readonly class ShowPlans
{
    /** The page's title. */
    public const string TITLE = 'Become a member';

    /**
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  OrganizationTime  $organization  The organization's name, for the public layout.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private RefusalsForPeople $refusals,
        private OrganizationTime $organization,
        private Factory $views,
    ) {}

    /**
     * The page.
     */
    public function __invoke(): Response
    {
        $plans = $this->api->listPlans();

        return new Response($this->views->make('public.join.plans', [
            'organizationName' => $this->organization->name(),
            'plans' => $plans instanceof Refusal ? [] : array_values(array_filter($plans->items, static fn (Plan $plan): bool => $plan->publicCanBuy)),
            'refusal' => $plans instanceof Refusal ? $this->refusals->forPerson($plans, 'listPlans') : null,
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }
}
