<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Membership;

use App\ApiClient\ApiClient;
use App\ApiClient\Person;
use App\ApiClient\Plan;
use App\ApiClient\Refusal;
use App\Services\Api\RefusalsForPeople;
use App\Services\Portal\PortalAnswers;
use App\Services\Portal\PortalPerson;
use App\Support\Portal\MembershipChoices;
use App\Support\Portal\PortalRefusals;
use App\Support\Portal\StandingWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Response;

/**
 * `GET /portal/membership/plan`: Change plan (docs/design.md MEM-7, POR-6): the plans the member may move to, as
 * `listPlans` gives them to the caller, each with its price, how many it covers and its description, and the
 * plan they are on left out. Each leads to its review, which shows what the change would charge before anything
 * is done ({@see ShowReviewPlanChange}): "Upgrade" for a dearer plan of the same term length, "Choose" for any
 * other. A membership whose plan cannot be changed now, or none, leads back to
 * Manage membership.
 */
final readonly class ShowChangePlan
{
    /** The page's title. */
    public const string TITLE = 'Change plan';

    /**
     * @param  ApiClient  $api  The API, for the plans.
     * @param  PortalPerson  $person  Who is signed in, and their memberships.
     * @param  PortalAnswers  $answers  The page when the API refuses the record.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  UrlGenerator  $urls  Manage membership.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private PortalPerson $person,
        private PortalAnswers $answers,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * Whether each plan is an upgrade of the one the member is on: dearer, of the same term length. Where the plan
     * they are on is not listed, none is called one.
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
            $upgrades[$plan->id] = $current !== null && $plan->term === $current->term && $plan->price->amount > $current->price->amount;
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
            return $this->answers->refusedPage($record ?? PortalRefusals::unreadable(), 'readPerson', self::TITLE);
        }
        $memberships = $this->person->memberships();
        $told = is_array($memberships) ? StandingWords::told($memberships) : null;
        if ($told === null || ! MembershipChoices::mayChangePlan($told)) {
            return new RedirectResponse($this->urls->route('portal.membership'), 303);
        }
        $plans = $this->api->listPlans();
        $all = $plans instanceof Refusal ? [] : $plans->items;
        $others = array_values(array_filter($all, static fn (Plan $plan): bool => $plan->id !== $told->plan->id));

        return new Response($this->views->make('portal.membership.plans', [
            'membership' => $told,
            'plans' => $others,
            'upgrades' => self::upgrades($all, $told->plan->id),
            'refused' => $plans instanceof Refusal ? $this->refusals->forPerson($plans, 'listPlans') : null,
        ])->render());
    }
}
