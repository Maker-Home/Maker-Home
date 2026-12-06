<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\ApiPool;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use App\Services\Api\RefusalsForPeople;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/queues/{queueKey}/items/{queueItemId}/assignee`: Assign to…, from a row's More (docs/design.md
 * QUE-2): the kit's search of the roll by the words of a name or an email address (listPeople), ten at a time
 * by its own cursor, only once something is typed. Each person found has Assign, a form that assigns the item
 * to them with the item's version tag ({@see SetQueueItemAssignee}) and goes back to the queue's page; a person
 * who does not work the queue is refused there, in the API's words, in the item's row. The item is read from
 * the page of the list it was shown on ({@see QueueItemOfPage}). Each search is a page of its own: its box is a
 * GET form, which works with script off.
 */
final readonly class FindQueueItemAssignee
{
    /** The page's title. */
    public const string TITLE = 'Assign to';

    /** The query's name of the words searched for. */
    public const string FIND = 'find';

    /** The query's name of the search's cursor. */
    public const string FOUND_CURSOR = 'foundCursor';

    /** How many people a page of the search shows. */
    private const int FEW = 10;

    /**
     * @param  QueueItemForm  $forms  The queue the path names.
     * @param  QueueItemOfPage  $items  The item.
     * @param  ApiPool  $pool  The request's reads.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RefusalsForPeople  $refusals  A refused search as the page shows it.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private QueueItemForm $forms,
        private QueueItemOfPage $items,
        private ApiPool $pool,
        private AdminAnswers $pages,
        private RefusalsForPeople $refusals,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's assignee, order and cursor, the words and the search's cursor in its query.
     * @param  string  $queueKey  The queue's key, from the path.
     * @param  string  $queueItemId  The item's id, from the path.
     *
     * @throws NotFoundHttpException For an item the page of the list no longer holds.
     */
    public function __invoke(Request $request, string $queueKey, string $queueItemId): Response
    {
        $queue = $this->forms->queue($queueKey);
        $kept = QueueItemForm::kept($request->query->all());
        $item = $this->items->find($queue, $queueItemId, $kept);
        if ($item instanceof Refusal) {
            return $this->pages->refusedPage($item, 'listQueueItems', self::TITLE);
        }
        if ($item === null) {
            throw new NotFoundHttpException;
        }
        $find = FormInput::query($request, self::FIND);
        $found = $find === null ? null : $this->pool->listPeople($find, cursor: FormInput::query($request, self::FOUND_CURSOR), limit: self::FEW, returnTotalSize: true)->answer();
        $refusal = $found instanceof Refusal ? $this->refusals->forPerson($found, 'listPeople') : null;

        return new Response($this->views->make('admin.queues.findAssignee', [
            'queue' => $queue,
            'item' => $item,
            'kept' => $kept,
            'find' => $find,
            'found' => $found instanceof Refusal ? null : $found,
            'refusal' => $refusal,
        ])->render(), $refusal === null ? 200 : AdminAnswers::statusOf($refusal));
    }
}
