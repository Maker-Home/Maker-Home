<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Jobs;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\SystemScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\QueryText;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/jobs`: the schedule (listScheduledJobs, docs/design.md OPS-12): the built-in jobs and the
 * jobs a person scheduled, each with its last run and last success, a page at a time by the API's
 * cursor. A job a person scheduled can be removed, after a confirm that names it; its runs and the job
 * queue are pages of their own.
 */
final readonly class ListScheduledJobs
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  The organization's time zone.
     * @param  SystemScreenAnswers  $answers  What the page before left.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  UrlGenerator  $urls  The pages' addresses.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private SystemScreenAnswers $answers,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the cursor in its query.
     */
    public function __invoke(Request $request): Response
    {
        $cursor = QueryText::of($request, 'cursor');
        $list = $this->api->listScheduledJobs($cursor);
        $refused = $list instanceof Refusal ? $this->refusals->forPerson($list, 'listScheduledJobs') : null;

        return new Response($this->views->make('admin.jobs.index', [
            'jobs' => $list instanceof Refusal ? [] : $list->items,
            'listRefusal' => $refused,
            'next' => $list instanceof Refusal || $list->nextCursor === null ? null : $this->urls->route('admin.jobs', ['cursor' => $list->nextCursor]),
            'first' => $cursor === null ? null : $this->urls->route('admin.jobs'),
            'zone' => $this->time->zone(),
            'done' => $this->answers->done(),
            'refusal' => $this->answers->refusal(),
        ])->render(), $refused === null ? 200 : AdminAnswers::statusOf($refused));
    }
}
