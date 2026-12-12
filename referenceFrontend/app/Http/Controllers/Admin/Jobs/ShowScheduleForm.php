<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Jobs;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SchedulableJob;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Admin\OrganizationTime;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/jobs/schedulable/{job}`: the form that puts one schedulable job on a schedule, or runs it
 * once now (scheduleJob, docs/design.md OPS-12), with a field for each parameter it declares. The job is
 * found in listSchedulableJobs, which is the only answer that holds its parameters. Scheduling asks for
 * a reauthentication each time (SEC-59), which the API says when the form is sent.
 */
final readonly class ShowScheduleForm
{
    /** The most pages of schedulable jobs read to find one: a bound on what the page costs. */
    private const int MOST_PAGES = 5;

    /** The most jobs a page of that list asks for: its largest page. */
    private const int PAGE_SIZE = 200;

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  ApiPool  $pool  The request's reads sent together.
     * @param  OrganizationTime  $time  The organization's time zone, in which a time to run is typed.
     * @param  AdminFeedback  $feedback  What the page before left.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private ApiPool $pool,
        private OrganizationTime $time,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  string  $job  The job's key, from the path.
     */
    public function __invoke(string $job): Response
    {
        $this->access->token();
        $found = $this->find($job);

        return new Response($this->views->make('admin.jobs.schedule', [
            'jobKey' => $job,
            'job' => $found instanceof SchedulableJob ? $found : null,
            'findRefusal' => $found instanceof ShownRefusal ? $found : null,
            'zone' => $this->time->zone(),
            'refusal' => $this->feedback->refusal(),
        ])->render(), $found instanceof ShownRefusal ? AdminResponses::statusOf($found) : 200);
    }

    /**
     * The schedulable job of a key, from the pages of the list.
     *
     * @param  string  $job  Its key.
     * @return SchedulableJob|ShownRefusal The job; the API's refusal, or not found for a key the list
     *                                     does not hold.
     */
    private function find(string $job): SchedulableJob|ShownRefusal
    {
        $cursor = null;
        for ($page = 0; $page < self::MOST_PAGES; $page++) {
            $list = $this->pool->listSchedulableJobs($cursor, self::PAGE_SIZE)->answer();
            if ($list instanceof Refusal) {
                return $this->refusals->forPerson($list, 'listSchedulableJobs');
            }
            foreach ($list->items as $item) {
                if ($item->job === $job) {
                    return $item;
                }
            }
            $cursor = $list->nextCursor;
            if ($cursor === null) {
                break;
            }
        }

        return new ShownRefusal(RefusalCode::NotFound->value, 'There is no job of that name to schedule.');
    }
}
