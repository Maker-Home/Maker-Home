<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\Lists\Steps;
use App\Support\Kit\NoPermission;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/plans/new`: a new plan's page, drawn by the plan's own page with no plan: the head with Back
 * alone to the list and Create where Save stands, and the same three sections, all made by one Create
 * (MEM-3, ACC-16).
 *
 * Every field and Create are drawn disabled with the kit's sentence for a person who may not make a plan,
 * and Areas, whose ticks the list of areas gives, for a person who may not list the areas; a new plan then
 * grants every area. The form carries an idempotency key, the one it last sent where that sending's
 * outcome is not known, so a second press makes no second plan (API-4).
 */
final readonly class ShowCreatePlan
{
    /**
     * @param  IdempotencyKeys  $keys  The form's idempotency key.
     * @param  PlanScreen  $screen  Which groups of the form are open to the person.
     * @param  UrlGenerator  $urls  The list, which Back leads to.
     */
    public function __construct(
        private Factory $views,
        private IdempotencyKeys $keys,
        private PlanScreen $screen,
        private UrlGenerator $urls,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the form's last sending left.
     */
    public function __invoke(Request $request): Response
    {
        $drawn = $this->screen->drawn(null);

        return new Response($this->views->make('admin.memberships.plan', [
            'plan' => null,
            'steps' => Steps::backAlone($this->urls->route(PlanList::ROUTE), ShowPlan::BACK_TO),
            'kept' => [],
            'etag' => null,
            ...$drawn,
            'saveWhyOff' => $drawn['open']['plan'] ? null : NoPermission::WORDS,
            'idempotencyKey' => $this->keys->forForm($request, CreatePlan::FORM),
        ])->render());
    }
}
