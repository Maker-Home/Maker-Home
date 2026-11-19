<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Jobs;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Contracts\ProvenAction;
use App\Services\Admin\SystemScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/jobs/{scheduledJobId}/remove`: take a job a person scheduled off the schedule
 * (removeScheduledJob, docs/design.md OPS-12), after the confirm on the schedule's page that names it. A
 * built-in job is declared in code and cannot be removed.
 *
 * It goes back to the page of the schedule it was pressed on: the form carries the schedule's cursor, so
 * a press made in place redraws that same page of it. A refusal keeps the job's id for that page, which
 * draws the refusal beside its Remove.
 */
final readonly class RemoveScheduledJob implements ProvenAction
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  SystemScreenAnswers  $answers  Sends the browser on.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  UrlGenerator  $urls  The schedule's page.
     */
    public function __construct(
        private ApiClient $api,
        private SystemScreenAnswers $answers,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
    ) {}

    /**
     * Remove it.
     *
     * @param  Request  $request  The form, with the schedule's cursor, which is offered again after a reauthentication.
     * @param  string  $scheduledJobId  The scheduled job's id, from the path.
     */
    public function __invoke(Request $request, string $scheduledJobId): RedirectResponse
    {
        $cursor = FormInput::text($request, ListScheduledJobs::CURSOR);
        $page = $this->urls->route('admin.jobs', $cursor === '' ? [] : [ListScheduledJobs::CURSOR => $cursor]);

        return $this->answers->carryOut($this, $request, 'removeScheduledJob', ['scheduledJobId' => $scheduledJobId], ['scheduledJobId' => $scheduledJobId], [ListScheduledJobs::JOB => $scheduledJobId], $page, $page);
    }

    /**
     * Make the call.
     *
     * @param  array<string, mixed>  $data  `scheduledJobId`.
     */
    #[\Override]
    public function perform(array $data): string|ShownRefusal
    {
        $removed = $this->api->removeScheduledJob(is_string($data['scheduledJobId'] ?? null) ? $data['scheduledJobId'] : '');

        return $removed instanceof Refusal ? $this->refusals->forPerson($removed, 'removeScheduledJob') : 'The task was removed from the schedule.';
    }
}
