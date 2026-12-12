<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\ApiPool;
use App\ApiClient\Person;
use App\ApiClient\Plan;
use App\ApiClient\PlanTerm;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalPerson;
use App\Services\Portal\PortalResponses;
use App\Support\Portal\MembershipChoices;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\StatusWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /portal/membership/plan`: Change plan (docs/design.md MEM-7, POR-6, D306): the plans the member may move
 * to, as `listPlans` gives them to the caller, each with its price, how many it covers and its description: a
 * member moves up only, so only the dearer plans of the same term length, and the yearly plans where they pay
 * monthly, are listed. Each leads with "Upgrade" to its review, which shows what the change would charge before
 * anything is done ({@see ShowReviewPlanChange}). A sentence under the list says a lower-priced plan is asked
 * for. A membership whose plan cannot be changed now, or none, leads back to Billing, where the membership's
 * card is.
 */
final readonly class ShowChangePlan
{
    /** The page's title. */
    public const string TITLE = 'Change plan';

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  PortalPerson  $person  Who is signed in, and their memberships.
     * @param  PortalResponses  $responses  The page when the API refuses the record.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  UrlGenerator  $urls  Billing.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiPool $pool,
        private PortalPerson $person,
        private PortalResponses $responses,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * Whether each plan is an upgrade of the one the member is on: dearer, of the same term length, or yearly where
     * they pay monthly. Where the plan they are on is not listed, none is called one.
     *
     * @param  list<Plan>  $plans  The plans listed.
     * @param  string  $currentId  The id of the plan they are on.
     * @return array<string, bool> By the plan's id.
     */
    public static function upgrades(array $plans, string $currentId): array
    {
        $current = null;
        foreach ($plans as $plan) {
            if ($plan->id === $currentId) {
                $current = $plan;
            }
        }
        $upgrades = [];
        foreach ($plans as $plan) {
            $upgrades[$plan->id] = $current !== null && $plan->id !== $current->id
                && (($plan->term === $current->term && $plan->price->amount > $current->price->amount) || ($current->term === PlanTerm::Monthly && $plan->term === PlanTerm::Yearly));
        }

        return $upgrades;
    }

    /**
     * The page.
     */
    public function __invoke(): Response|RedirectResponse
    {
        $record = $this->person->record();
        if (! $record instanceof Person) {
            return $this->responses->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }
        $memberships = $this->person->memberships();
        $told = is_array($memberships) ? StatusWords::told($memberships) : null;
        if ($told === null || ! MembershipChoices::mayChangePlan($told)) {
            return new RedirectResponse($this->urls->route('portal.payments'), 303);
        }
        $plans = $this->pool->listPlans()->answer();
        $all = $plans instanceof Refusal ? [] : $plans->items;
        $upgrades = self::upgrades($all, $told->plan->id);
        $offered = array_values(array_filter($all, static fn (Plan $plan): bool => $upgrades[$plan->id]));

        return new Response($this->views->make('portal.membership.plans', [
            'membership' => $told,
            'plans' => $offered,
            'refused' => $plans instanceof Refusal ? $this->refusals->forPerson($plans, 'listPlans') : null,
        ])->render());
    }
}
