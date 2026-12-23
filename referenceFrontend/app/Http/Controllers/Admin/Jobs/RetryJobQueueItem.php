<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Jobs;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Contracts\ProvenAction;
use App\Services\Admin\SystemScreenResponses;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use App\Support\Api\ShownRefusal;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /admin/jobs/queue/{jobQueueItemId}/retry`: try a failed item of the job queue again
 * (retryJobQueueItem, `docs/reference/architecture.md`). An item that has not failed is refused by the API,
 * in its own words.
 *
 * It goes back to the background jobs as they were shown when it was pressed: the form carries the
 * list's filters, its page and the open view, read again by the list's reader, so a press made in place
 * redraws the rows of that same list. A refusal keeps the item's id for that page, which draws the
 * refusal beside its Try again.
 */
final readonly class RetryJobQueueItem implements ProvenAction
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  SystemScreenResponses  $responses  Sends the browser on.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  ListRegistry  $lists  The registered lists, the background jobs among them.
     * @param  ListBars  $bars  The list's address.
     */
    public function __construct(
        private ApiClient $api,
        private SystemScreenResponses $responses,
        private RefusalsForPeople $refusals,
        private ListRegistry $lists,
        private ListBars $bars,
    ) {}

    /**
     * Try it again.
     *
     * @param  Request  $request  The form, with the list's filters, its cursor and its open view, which is
     *                            offered again after a reauthentication.
     * @param  string  $jobQueueItemId  The item's id, from the path.
     */
    public function __invoke(Request $request, string $jobQueueItemId): RedirectResponse
    {
        $list = $this->lists->named(JobQueueList::ROUTE, JobQueueList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->request->all()));
        $asked = FormInput::text($request, ListDeclaration::VIEW);
        $view = $asked !== '' && $this->bars->namesView($list, $asked) ? $asked : null;
        $page = $this->bars->url($list, $query, $view);

        return $this->responses->carryOut($this, $request, 'retryJobQueueItem', ['jobQueueItemId' => $jobQueueItemId], ['jobQueueItemId' => $jobQueueItemId], [ListJobQueueItems::ITEM => $jobQueueItemId], $page, $page);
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

        return $retried instanceof Refusal ? $this->refusals->forPerson($retried, 'retryJobQueueItem') : 'Retry ordered';
    }
}
