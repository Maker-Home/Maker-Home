<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\QueueItem;
use App\ApiClient\QueueKey;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\Payments\RefundOfItem;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use App\Support\Admin\FormInput;
use App\Support\Admin\Lists\ListBars;
use App\Support\Admin\Lists\ListDeclaration;
use App\Support\Admin\Lists\ListReader;
use App\Support\Admin\Lists\ListRegistry;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/queues/{queueKey}`: a queue's items (docs/design.md QUE-2, listQueueItems) as one table, each
 * with what it is about and the way to where it is fixed ({@see RecordLinks}), its details, since when, or on
 * a queue that counts repeats its count, first seen and last seen, its assignee and its notes, with Resolve on
 * such a queue, and Assign to me, Assign to…, Unassign and Add note on every one. Whether the queue counts
 * repeats is read from its items, each of which then carries its count. The list pages by the API's cursor,
 * and is drawn from what it declares ({@see QueueItemsList}): its address is read by the list's reader, and
 * over the items stands the list's bar ({@see ListBars}) with the Assignee pill, sent by its Apply, and Sort;
 * an address the reader had to mend is answered with a redirect to the address as mended. An item leaves
 * when its fact changes, or, on a queue that counts repeats, when it is resolved. A holder of the queue's
 * settings is led to them. An item about a registration says its class, its first day and what it needs,
 * and leads to the registration ({@see NotEarnedItems}). An item about an instructor's request says what was
 * asked and the class with its first day, and leads to the request ({@see ChangeRequestItems}). An item
 * about an event whose attendance is due says the class, its first day and who teaches it, and leads to its
 * attendance page ({@see AttendanceDueItems}). An item of the queues of class demand names its course, its
 * class or what an offer to teach is for ({@see ClassDemandItems}). A payment's item whose refund for a
 * canceled event was not made says why, with what is owed back, and offers the payment's own Refund (not for
 * one paid outside this site) and Record a refund made outside, each in a modal holding the amount owed and
 * the item's lines ({@see RefundOfItem}), drawn disabled for a person who may not refund. A refund made
 * outside, saved, redraws the items in place; a refund ordered leads on to the order's page, where it is
 * confirmed, as from the payment's page. An item of the queue out of step with the source says what the
 * source should show of its person and the two days paid through (QueueWords::sourceRollWanted()), and leads
 * to the membership's page as well as to the person's ({@see RecordLinks::leadsOn()}).
 *
 * Resolve, Assign to me and Unassign act in place (public/assets/parts.js), and so does a save of a note, of
 * a refund made outside or of the queue's settings in their modal: each redraws the items ({@see ITEMS}),
 * with its refusal in the item's row, or, for an item no longer on the page, at the top of the items.
 */
final readonly class ShowQueue
{
    /** The part that holds the queue's items and their pager, which every form of an item redraws. */
    public const string ITEMS = 'queueItemsList';

    /**
     * @param  CurrentPerson  $access  Who the person is, to assign an item to them, and what they may call.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RecordLinks  $links  Where each item leads.
     * @param  NotEarnedItems  $notEarned  What an item about a registration says, and where it leads.
     * @param  Factory  $views  Blade.
     * @param  ChangeRequestItems  $changeRequests  What an item about an instructor's request says, and where it leads.
     * @param  AttendanceDueItems  $attendanceDue  What an item about an event whose attendance is due says, and where it leads.
     * @param  ClassDemandItems  $classDemand  What an item of the queues of class demand says, and where it leads.
     * @param  QueueItemsList  $list  The list's calls to the API.
     * @param  ListRegistry  $lists  The registered lists, this one among them.
     * @param  ListBars  $bars  The list's bar.
     */
    public function __construct(
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private RecordLinks $links,
        private NotEarnedItems $notEarned,
        private Factory $views,
        private ChangeRequestItems $changeRequests,
        private AttendanceDueItems $attendanceDue,
        private ClassDemandItems $classDemand,
        private QueueItemsList $list,
        private ListRegistry $lists,
        private ListBars $bars,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filter and the cursor in its query.
     * @param  string  $queueKey  The queue's key, from the path.
     *
     * @throws NotFoundHttpException For a key that is no queue's.
     */
    public function __invoke(Request $request, string $queueKey): Response|RedirectResponse
    {
        $queue = QueueKey::tryFrom($queueKey) ?? throw new NotFoundHttpException;
        $list = $this->lists->named(QueueItemsList::ROUTE, QueueItemsList::OPERATION);
        $fixed = [QueueItemsList::QUEUE => $queue->value];
        $query = $this->bars->shownOnly($list, ListReader::read($list, $request->query->all(), $fixed));
        $asked = FormInput::query($request, ListDeclaration::VIEW);
        $view = $asked !== null && $this->bars->namesView($list, $asked) ? $asked : null;
        $mended = $this->bars->mended($list, $request->query->all(), $query, $view);
        if ($mended !== null) {
            return new RedirectResponse($mended, 303);
        }
        $bar = $this->bars->bar($list, $query, $view);
        if ($bar->openView !== $view) {
            return new RedirectResponse($this->bars->address($list, $query, null), 303);
        }
        $cursor = $query->get(ListDeclaration::CURSOR);
        $items = $this->list->page($queue, $query);
        if ($items instanceof Refusal) {
            return $this->pages->refusedPage($items, 'listQueueItems', 'Needs attention');
        }

        $links = [];
        foreach ($items->items as $item) {
            $links[$item->id] = $item->person === null || RecordLinks::leadsOn($item) ? $this->links->for($item) : null;
        }
        $notEarned = [...$this->notEarned->of($items->items), ...$this->changeRequests->of($items->items, $this->bars->from($list, $query)), ...$this->attendanceDue->of($items->items), ...$this->classDemand->of($items->items)];
        foreach ($notEarned as $itemId => $shown) {
            $links[$itemId] = $shown['link'];
        }

        return new Response($this->views->make('admin.queues.show', [
            'queue' => $queue,
            'items' => $items,
            'bar' => $bar,
            'resolvable' => array_filter($items->items, static fn (QueueItem $item): bool => $item->count !== null) !== [],
            'kept' => QueueItemForm::kept($request->query->all()),
            'listQuery' => array_diff_key(QueueItemForm::kept($request->query->all()), [ListDeclaration::CURSOR => true]),
            'mayFindPeople' => $this->access->mayCall('listPeople'),
            'cursor' => $cursor,
            'personId' => $this->access->id(),
            'links' => $links,
            'notEarned' => $notEarned,
        ])->render());
    }
}
