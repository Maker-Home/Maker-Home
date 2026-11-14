<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Jobs;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SchedulableJob;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\OrganizationTime;
use App\Services\Admin\SystemScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Response;

/**
 * `GET /admin/jobs/schedulable/{job}`: the form that puts one schedulable job on a schedule, or runs it
 * once now (scheduleJob, docs/design.md OPS-12), with a field for each parameter it declares. The job is
 * found in listSchedulableJobs, which is the only answer that holds its parameters. Scheduling asks for
 * a fresh proof each time (SEC-59), which the API says when the form is sent.
 */
final readonly class ShowScheduleForm
{
    /** The most pages of schedulable jobs read to find one: a bound on what the page costs. */
    private const int MOST_PAGES = 5;

    /** The most jobs a page of that list asks for: its largest page. */
    private const int PAGE_SIZE = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  OrganizationTime  $time  The organization's time zone, in which a time to run is typed.
     * @param  SystemScreenAnswers  $answers  What the page before left.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private ApiClient $api,
        private OrganizationTime $time,
        private SystemScreenAnswers $answers,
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
        $found = $this->find($job);

        return new Response($this->views->make('admin.jobs.schedule', [
            'jobKey' => $job,
            'job' => $found instanceof SchedulableJob ? $found : null,
            'findRefusal' => $found instanceof ShownRefusal ? $found : null,
            'zone' => $this->time->zone(),
            'refusal' => $this->answers->refusal(),
        ])->render(), $found instanceof ShownRefusal ? AdminAnswers::statusOf($found) : 200);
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
            $list = $this->api->listSchedulableJobs($cursor, self::PAGE_SIZE);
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

        return new ShownRefusal(RefusalCode::NotFound->value, 'There is no job of that name that can be scheduled.');
    }
}
