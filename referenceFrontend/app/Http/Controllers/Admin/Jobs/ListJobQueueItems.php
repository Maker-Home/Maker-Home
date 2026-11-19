<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Jobs;

use App\ApiClient\ApiClient;
use App\ApiClient\JobQueueItemState;
use App\ApiClient\PermissionKey;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\QueryText;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/jobs/queue`: the job queue, the work that follows from something that happened
 * (listJobQueueItems, docs/design.md section 5.5, OPS-4), filtered by state and by type of work, a page
 * at a time by the API's cursor. A failed item stays visible and can be tried again.
 */
final readonly class ListJobQueueItems
{
    /** The query's filters, as the operation names them. */
    public const array FILTERS = ['state', 'type'];

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  The organization's time zone.
     * @param  AdminFeedback  $feedback  What the page before left.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  Factory  $views  Blade.
     * @param  CurrentPerson  $access  Whether the person may try a failed item again.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
        private CurrentPerson $access,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $filters = QueryText::all($request, self::FILTERS);
        $cursor = QueryText::of($request, 'cursor');
        $list = $this->api->listJobQueueItems(JobQueueItemState::tryFrom($filters['state'] ?? ''), $filters['type'] ?? null, $cursor);
        $refused = $list instanceof Refusal ? $this->refusals->forPerson($list, 'listJobQueueItems') : null;

        return new Response($this->views->make('admin.jobs.queue', [
            'mayRetry' => $this->access->holds(PermissionKey::SystemJobRetry),
            'items' => $list instanceof Refusal ? [] : $list->items,
            'filters' => $filters,
            'states' => JobQueueItemState::cases(),
            'listRefusal' => $refused,
            'next' => $list instanceof Refusal || $list->nextCursor === null ? null : $this->urls->route('admin.jobs.queue', [...$filters, 'cursor' => $list->nextCursor]),
            'first' => $cursor === null ? null : $this->urls->route('admin.jobs.queue', $filters),
            'zone' => $this->time->zone(),
            'done' => $this->feedback->notice(),
            'refusal' => $this->feedback->refusal(),
        ])->render(), $refused === null ? 200 : AdminAnswers::statusOf($refused));
    }
}
