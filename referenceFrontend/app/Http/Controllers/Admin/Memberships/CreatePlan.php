<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/plans`: make a plan (docs/design.md MEM-3, createPlan), with its price, term, people
 * covered, grace period, and whether it needs approval, may be paused and can be bought by the public.
 */
final readonly class CreatePlan
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  UrlGenerator  $urls  The plan's page and the form's.
     * @param  FormOutcome  $outcome  Where the browser goes next.
     */
    public function __construct(
        private ApiClient $api,
        private UrlGenerator $urls,
        private FormOutcome $outcome,
    ) {}

    /**
     * Send it.
     *
     * @param  Request  $request  The form's request.
     */
    public function __invoke(Request $request): RedirectResponse
    {
        $backTo = $this->urls->route('admin.plans.create');
        $plan = (new PlanInput($request))->toCreate();
        $made = $plan instanceof Refusal ? $plan : $this->api->createPlan($plan);
        if ($made instanceof Refusal) {
            return $this->outcome->refused($request, $made, 'createPlan', 'plan', $backTo);
        }

        return $this->outcome->done($request, $this->urls->route('admin.plans.show', ['planId' => $made->id]), 'The plan was made.');
    }
}
