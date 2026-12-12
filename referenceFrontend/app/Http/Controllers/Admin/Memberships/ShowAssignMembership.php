<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiPool;
use App\ApiClient\PlanList;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/people/{personId}/memberships/new`: the form that assigns a person a membership
 * (docs/design.md MEM-11, D309), either to be paid by the member or sponsored, without charge, with a
 * reason and an end date where there is one. It is opened from the person's page; the plans to choose from are the API's (listPlans). The
 * form carries an idempotency key ({@see IdempotencyKeys}), the one it last sent where that sending's
 * outcome is not known, so a press after an unsure answer assigns no second membership.
 */
final readonly class ShowAssignMembership
{
    /** The most plans offered: the largest page the API gives. */
    private const int PLANS = 200;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  AdminResponses  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  Makes the plans' refusal fit to show.
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private AdminResponses $pages,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $personId  The person's id, from the path.
     */
    public function __invoke(Request $request, string $personId): Response
    {
        $this->access->token();
        $askedPerson = $this->pool->readPerson($personId);
        $askedPlans = $this->pool->listPlans(limit: self::PLANS);
        $person = $askedPerson->answer();
        if ($person instanceof Refusal) {
            return $this->pages->refusedPage($person, 'readPerson', 'Assign a membership');
        }
        $plans = $askedPlans->answer();

        return new Response($this->views->make('admin.memberships.assign', [
            'person' => $person,
            'plans' => $plans instanceof PlanList ? $plans->items : [],
            'plansRefusal' => $plans instanceof Refusal ? $this->refusals->forPerson($plans, 'listPlans') : null,
            'idempotencyKey' => $this->keys->forForm($request, AssignMembership::FORM),
        ])->render());
    }
}
