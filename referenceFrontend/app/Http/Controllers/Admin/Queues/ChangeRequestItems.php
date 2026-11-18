<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin\Queues;

use App\ApiClient\ApiClient;
use App\ApiClient\CalendarEvent;
use App\ApiClient\CalendarMeeting;
use App\ApiClient\EventChangeRequest;
use App\ApiClient\EventChangeRequestList;
use App\ApiClient\EventChangeRequestState;
use App\ApiClient\PermissionKey;
use App\ApiClient\QueueItem;
use App\ApiClient\QueueRecordType;
use App\Services\Admin\CurrentPerson;
use App\Support\Events\ChangeRequestWords;
use App\Support\Portal\OnItsWayWords;
use Illuminate\Contracts\Routing\UrlGenerator;

/**
 * What an item of the queue "Requests from instructors" says (docs/design.md QUE-3, EVT-11): what the
 * instructor named at its head asked, move or cancel, and the class with its first day, "Asked to move
 * Router Table, Saturday, March 14."; and where it opens: the request's page, for an admin who may read
 * the requests. The item names only the request, so the requests waiting are read once
 * (`listChangeRequests`), as large a page as a list gives, and each class once (`readEvent`) for its first
 * day. Where a request cannot be read, the item says nothing more than the person.
 */
final readonly class ChangeRequestItems
{
    /** How many requests waiting are read: one page, as large as a list gives. */
    private const int MOST = 200;

    /**
     * @param  ApiClient  $api  The API.
     * @param  CurrentPerson  $access  Whether the admin may open the request's page.
     * @param  UrlGenerator  $urls  The request's page.
     */
    public function __construct(
        private ApiClient $api,
        private CurrentPerson $access,
        private UrlGenerator $urls,
    ) {}

    /**
     * What each item about a request says, and where it leads.
     *
     * @param  list<QueueItem>  $items  The page's items.
     * @return array<string, array{line: ?string, link: ?array{label: string, address: string}}> By the item's id, for the items about a request alone.
     */
    public function of(array $items): array
    {
        $about = array_values(array_filter($items, static fn (QueueItem $item): bool => $item->record->type === QueueRecordType::EventChangeRequest));
        if ($about === []) {
            return [];
        }
        $waiting = $this->api->listChangeRequests(EventChangeRequestState::Pending, null, self::MOST);
        $requests = [];
        foreach ($waiting instanceof EventChangeRequestList ? $waiting->items : [] as $request) {
            $requests[$request->id] = $request;
        }
        $events = [];
        $shown = [];
        foreach ($about as $item) {
            $request = $requests[$item->record->id] ?? null;
            if ($request === null) {
                $shown[$item->id] = ['line' => null, 'link' => null];

                continue;
            }
            $eventId = $request->event->id;
            if (! array_key_exists($eventId, $events)) {
                $read = $this->api->readEvent($eventId);
                $events[$eventId] = $read instanceof CalendarEvent ? $read : null;
            }
            $shown[$item->id] = [
                'line' => self::line($request, $events[$eventId]),
                'link' => $this->access->holds(PermissionKey::EventsChangeRequestView)
                    ? ['label' => 'The request', 'address' => $this->urls->route('admin.events.changeRequests.show', ['eventId' => $eventId, 'eventChangeRequestId' => $request->id])]
                    : null,
            ];
        }

        return $shown;
    }

    /**
     * The item's line: what was asked, and the class with its first day where the class can be read.
     *
     * @param  EventChangeRequest  $request  The request.
     * @param  ?CalendarEvent  $event  Its class; null where it cannot be read.
     */
    private static function line(EventChangeRequest $request, ?CalendarEvent $event): ?string
    {
        $verb = ChangeRequestWords::verb($request->type);
        if ($verb === null) {
            return null;
        }
        $days = array_map(static fn (CalendarMeeting $meeting): string => $meeting->day, $event->meetings ?? []);
        sort($days);

        return 'Asked to '.$verb.' '.$request->event->title.($days === [] ? '' : ', '.OnItsWayWords::day($days[0])).'.';
    }
}
