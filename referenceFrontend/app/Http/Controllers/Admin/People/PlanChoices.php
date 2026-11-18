<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\PlanList;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\RecordChoices;

/**
 * The plans the list of people is filtered by (docs/design.md ADM-1, listPlans): the API's, asked only of
 * a person who may see plans, up to the largest page it gives.
 */
final readonly class PlanChoices implements RecordChoices
{
    /** The most plans offered: the largest page the API gives. */
    private const int PLANS = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
    ) {}

    /**
     * The plans, each name by its id.
     *
     * @return ?array<string, string> Null where the person may not see plans, or the API refused.
     */
    #[\Override]
    public function choices(): ?array
    {
        if (! $this->access->holds(PermissionKey::MembersPlanView)) {
            return null;
        }
        $plans = $this->api->listPlans(limit: self::PLANS);
        if (! $plans instanceof PlanList) {
            return null;
        }
        $choices = [];
        foreach ($plans->items as $plan) {
            $choices[$plan->id] = $plan->name;
        }

        return $choices;
    }
}
