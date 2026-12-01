<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\People;

use App\ApiClient\ApiPool;
use App\ApiClient\PendingCall;
use App\ApiClient\PlanList;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\Lists\RecordChoices;
use Illuminate\Container\Attributes\Scoped;

/**
 * The plans the list of people is filtered by (docs/design.md ADM-1, listPlans): the API's, asked only of
 * a person who may see plans, up to the largest page it gives.
 */
#[Scoped]
final class PlanChoices implements RecordChoices
{
    /** The most plans offered: the largest page the API gives. */
    private const int PLANS = 200;

    /** Whether the read has been asked in this request. */
    private bool $askedOnce = false;

    /** @var ?PendingCall<PlanList> The read asked; null until it is, or where the person may not make it. */
    private ?PendingCall $asked = null;

    /**
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  CurrentPerson  $access  What the person may do.
     */
    public function __construct(
        private readonly ApiPool $pool,
        private readonly CurrentPerson $access,
    ) {}

    /**
     * Ask for the read the choices are made of, in the request's pool, once, where the person may make it.
     */
    #[\Override]
    public function ask(): void
    {
        if ($this->askedOnce) {
            return;
        }
        $this->askedOnce = true;
        if ($this->access->mayCall('listPlans')) {
            $this->asked = $this->pool->listPlans(limit: self::PLANS);
        }
    }

    /**
     * The plans, each name by its id.
     *
     * @return ?array<string, string> Null where the person may not see plans, or the API refused.
     */
    #[\Override]
    public function choices(): ?array
    {
        $this->ask();
        $plans = $this->asked?->answer();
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
