<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Memberships;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/plans/{planId}/hours/edit`: Edit hours, from the Hours card on a plan's page
 * (docs/design.md MEM-3, ACC-16): the plan (readPlan), whose answer gives its weekly hours. It carries
 * the plan's version tag as this view read it ({@see RecordTags}). A form's own page: the plan's page
 * opens it in a modal.
 */
final readonly class ShowPlanHours
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  AdminAnswers  $pages  The page when the API refuses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with what the last sending of the form left.
     * @param  string  $planId  The plan's id, from the path.
     */
    public function __invoke(Request $request, string $planId): Response
    {
        $plan = $this->api->readPlan($planId);
        if ($plan instanceof Refusal) {
            return $this->pages->refusedPage($plan, 'readPlan', 'Edit hours');
        }

        return new Response($this->views->make('admin.memberships.hoursForm', ['plan' => $plan, 'etag' => RecordTags::forForm($request, SetPlanHours::FORM, $plan->etag)])->render());
    }
}
