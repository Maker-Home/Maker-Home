<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\Refusal;
use App\Services\Admin\AdminAnswers;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/queues/{queueKey}/items/{queueItemId}/notes`: an item's notes (docs/design.md QUE-2), the
 * form's own page that the count of a row's notes and Add note open in the kit's modal: the notes, oldest
 * first, with who wrote each where the API names them, and under them the form that adds one
 * ({@see AddQueueItemNote}). The item is read from the page of the list it was shown on ({@see QueueItemOfPage}),
 * whose assignee, order and cursor its address carries; an item no longer on it is not found.
 */
final readonly class ShowQueueItemNotes
{
    /** The page's title. */
    public const string TITLE = 'Notes';

    /**
     * @param  QueueItemForm  $forms  The queue the path names.
     * @param  QueueItemOfPage  $items  The item.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  Factory  $views  Blade.
     */
    public function __construct(
        private QueueItemForm $forms,
        private QueueItemOfPage $items,
        private AdminAnswers $pages,
        private Factory $views,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the list's assignee, order and cursor in its query.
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

        return new Response($this->views->make('admin.queues.notes', [
            'queue' => $queue,
            'item' => $item,
            'kept' => $kept,
        ])->render());
    }
}
