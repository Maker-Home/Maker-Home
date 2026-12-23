<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Jobs;

use App\ApiClient\JobQueueItem;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\AdminResponses;
use App\Services\Admin\CurrentPerson;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/**
 * `GET /admin/jobs/queue`: the background jobs, the work that follows from something that happened
 * (listJobQueueItems, `docs/reference/architecture.md`, OPS-4, ADM-1), drawn from what the list declares
 * ({@see JobQueueList}): its address is read by the list's reader, and the API is asked with that, paged
 * by its cursor. Over the jobs stands the list's bar ({@see ListBars}): Views, with the built-in views;
 * then the bar's one form, with Status and Job type, sent by its one Apply; then Clear all. An address
 * the reader had to mend is answered with a redirect to the address as mended before anything is read for
 * the bar. A refusal of the list is shown above the jobs in the API's words, on a page answered with the
 * status that refusal has on every screen ({@see AdminResponses::statusOf()}). A failed job stays visible
 * and can be tried again, in place (public/assets/parts.js): Try again redraws the list's results. What
 * it left is said as the notice; a refusal of it is drawn beside the job's Try again, or, where the job
 * is no longer on the page, as the notice.
 */
final readonly class ListJobQueueItems
{
    /** The field of Try again's form that names the job, kept for the page a refusal comes back to. */
    public const string ITEM = 'jobQueueItemId';

    /**
     * @param  CurrentPerson  $access  Who is calling, read first.
     * @param  JobQueueList  $items  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     * @param  AdminFeedback  $feedback  What the page before left.
     * @param  RefusalsForPeople  $refusals  Turns a refusal into what the page shows.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private CurrentPerson $access,
        private JobQueueList $items,
        private ListRegistry $lists,
        private ListBars $bars,
        private AdminFeedback $feedback,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filters and the cursor in its query.
     */
    public function __invoke(Request $request): Response|RedirectResponse
    {
        $this->access->token();
        $list = $this->lists->named(JobQueueList::ROUTE, JobQueueList::OPERATION);
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all()));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        // What the bar reads goes in the first round; the list itself once the address stands.
        $this->bars->ask($list, $query);
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->url($list, $query, null), 303);
        }
        $items = $this->items->page($query);
        $refused = $items instanceof Refusal ? $this->refusals->forPerson($items, JobQueueList::OPERATION) : null;
        $refusal = $this->feedback->refusal();
        $refusedFor = $request->old(self::ITEM);
        $onPage = $items instanceof Refusal ? [] : array_map(static fn (JobQueueItem $item): string => $item->id, $items->items);
        $besideRow = $refusal !== null && is_string($refusedFor) && in_array($refusedFor, $onPage, true) ? $refusedFor : null;

        return new Response($this->views->make('admin.jobs.queue', [
            'items' => $items instanceof Refusal ? null : $items,
            'listRefusal' => $refused,
            'bar' => $bar,
            'cursor' => $query->get(ListDeclaration::CURSOR),
            'kept' => $query->withoutPage(),
            'view' => $view,
            'done' => $this->feedback->notice(),
            'refusal' => $besideRow === null ? $refusal : null,
            'rowRefusal' => $besideRow === null ? null : $refusal,
            'refusedFor' => $besideRow,
        ])->render(), $refused === null ? 200 : AdminResponses::statusOf($refused));
    }
}
