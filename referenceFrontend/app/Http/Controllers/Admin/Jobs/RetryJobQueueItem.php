<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Jobs;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Contracts\ProvenAction;
use App\Services\Admin\SystemScreenAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/jobs/queue/{jobQueueItemId}/retry`: try a failed item of the job queue again
 * (retryJobQueueItem, docs/design.md section 5.5). An item that has not failed is refused by the API,
 * in its own words.
 */
final readonly class RetryJobQueueItem implements ProvenAction
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  SystemScreenAnswers  $answers  Sends the browser on.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  UrlGenerator  $urls  The queue's page.
     */
    public function __construct(
        private ApiClient $api,
        private SystemScreenAnswers $answers,
        private RefusalsForPeople $refusals,
        private UrlGenerator $urls,
    ) {}

    /**
     * Try it again.
     *
     * @param  Request  $request  The form, which is offered again after a fresh proof.
     * @param  string  $jobQueueItemId  The item's id, from the path.
     */
    public function __invoke(Request $request, string $jobQueueItemId): RedirectResponse
    {
        $page = $this->urls->route('admin.jobs.queue');

        return $this->answers->carryOut($this, $request, 'retryJobQueueItem', ['jobQueueItemId' => $jobQueueItemId], ['jobQueueItemId' => $jobQueueItemId], [], $page, $page);
    }

    /**
     * Make the call.
     *
     * @param  array<string, mixed>  $data  `jobQueueItemId`.
     */
    #[\Override]
    public function perform(array $data): string|ShownRefusal
    {
        $retried = $this->api->retryJobQueueItem(is_string($data['jobQueueItemId'] ?? null) ? $data['jobQueueItemId'] : '');

        return $retried instanceof Refusal ? $this->refusals->forPerson($retried, 'retryJobQueueItem') : "The {$retried->kind} item is waiting to be tried again.";
    }
}
