<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\ApiClient;
use App\ApiClient\PermissionKey;
use App\ApiClient\QueueKey;
use App\ApiClient\Refusal;
use App\Http\Controllers\Admin\Money\Payments\RefundOfItem;
use App\Services\Admin\AdminAnswers;
use App\Services\Admin\CurrentPerson;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /admin/queues/{queueKey}`: a queue's items (docs/design.md QUE-2, listQueueItems), each with the
 * record it is about and the way to where it is fixed ({@see RecordLinks}), since when, who took it and
 * its notes, with taking, taking again to keep it (a take lapses after a while, R105), letting go and
 * adding a note. The list pages by the API's cursor and can be narrowed to items taken or not. An item
 * leaves when its fact changes, so there is nothing here to tick off. A holder of the queue's settings
 * is led to them. An item about a registration says its class, its first day and what it needs, and
 * leads to the registration ({@see NotEarnedItems}). An item about an instructor's request says what was
 * asked and the class with its first day, and leads to the request ({@see ChangeRequestItems}). An item
 * about an event whose attendance is due says the class, its first day and who teaches it, and leads to
 * its attendance page ({@see AttendanceDueItems}). An item of the queues of class demand names its course,
 * its class or what an offer to teach is for ({@see ClassDemandItems}). A payment's item whose refund for a
 * canceled event was not made says why, with what is owed back, and offers the payment's own Refund (not for
 * one paid outside this site) and Record a refund made outside, each in a modal holding the amount owed
 * and the item's lines ({@see RefundOfItem}), drawn
 * disabled for a person who may not refund. A refund made outside, saved, redraws the items in place;
 * a refund ordered leads on to the order's page, where it is confirmed, as from the payment's page. An
 * item of the queue out of step with the source says what the source should show of its person and the
 * two days paid through (QueueWords::sourceRollWanted()), and leads to the membership's page as well as to the
 * person's ({@see RecordLinks::leadsOn()}).
 *
 * Take it, Keep it, Let it go and Add the note act in place (public/assets/parts.js), and so does a save
 * of the queue's settings in their modal: each redraws the items ({@see ITEMS}), with its refusal beside
 * the item's forms, or, for an item no longer on the page, at the top of the items.
 */
final readonly class ShowQueue
{
    /** The part that holds the queue's items and their pager, which every form of an item redraws. */
    public const string ITEMS = 'queueItemsList';

    /** The query's values for the taken filter, and what each asks the API. */
    public const array TAKEN = ['yes' => true, 'no' => false];

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  Who the person is, to offer letting go of what they took.
     * @param  AdminAnswers  $pages  The page for a refusal.
     * @param  RecordLinks  $links  Where each item leads.
     * @param  NotEarnedItems  $notEarned  What an item about a registration says, and where it leads.
     * @param  Factory  $views  Blade.
     * @param  ChangeRequestItems  $changeRequests  What an item about an instructor's request says, and where it leads.
     * @param  AttendanceDueItems  $attendanceDue  What an item about an event whose attendance is due says, and where it leads.
     * @param  ClassDemandItems  $classDemand  What an item of the queues of class demand says, and where it leads.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private AdminAnswers $pages,
        private RecordLinks $links,
        private NotEarnedItems $notEarned,
        private Factory $views,
        private ChangeRequestItems $changeRequests,
        private AttendanceDueItems $attendanceDue,
        private ClassDemandItems $classDemand,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, with the filter and the cursor in its query.
     * @param  string  $queueKey  The queue's key, from the path.
     *
     * @throws NotFoundHttpException For a key that is no queue's.
     */
    public function __invoke(Request $request, string $queueKey): Response
    {
        $queue = QueueKey::tryFrom($queueKey) ?? throw new NotFoundHttpException;
        $takenFilter = $request->query('taken');
        $takenFilter = is_string($takenFilter) && array_key_exists($takenFilter, self::TAKEN) ? $takenFilter : null;
        $cursor = $request->query('cursor');
        $cursor = is_string($cursor) && $cursor !== '' ? $cursor : null;
        $items = $this->api->listQueueItems($queue, $takenFilter === null ? null : self::TAKEN[$takenFilter], $cursor);
        if ($items instanceof Refusal) {
            return $this->pages->refusedPage($items, 'listQueueItems', 'Needs attention');
        }

        $links = [];
        foreach ($items->items as $item) {
            $links[$item->id] = $item->person === null || RecordLinks::leadsOn($item) ? $this->links->for($item) : null;
        }
        $notEarned = [...$this->notEarned->of($items->items), ...$this->changeRequests->of($items->items), ...$this->attendanceDue->of($items->items), ...$this->classDemand->of($items->items)];
        foreach ($notEarned as $itemId => $shown) {
            $links[$itemId] = $shown['link'];
        }

        return new Response($this->views->make('admin.queues.show', [
            'queue' => $queue,
            'items' => $items,
            'takenFilter' => $takenFilter,
            'cursor' => $cursor,
            'personId' => $this->access->id(),
            'links' => $links,
            'notEarned' => $notEarned,
            'mayManage' => $this->access->holds(PermissionKey::SystemQueueManage),
            'mayRefund' => $this->access->holds(PermissionKey::MoneyPaymentRefund),
        ])->render());
    }
}
