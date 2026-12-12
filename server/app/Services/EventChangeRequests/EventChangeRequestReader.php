<?php

declare(strict_types=1);

namespace App\Services\EventChangeRequests;

use App\Enums\EventChangeRequests\EventChangeRequestState;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Models\Events\Event;
use App\Support\Api\CursorPager;
use App\Support\Api\Neighbors;
use App\Support\Api\Page;
use App\Support\Api\PageRequest;
use App\Support\Refusal;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * Requests to move or cancel a class as they stand (docs/design.md EVT-11): one by its id, the one each of
 * some classes has waiting, the pages of a list, newest first, and one request's place in its class's list. It writes nothing.
 */
final readonly class EventChangeRequestReader
{
    /**
     * @param  CursorPager  $pager  Pages a list.
     */
    public function __construct(private CursorPager $pager) {}

    /**
     * A request by its public id; null for none.
     *
     * @param  string  $publicId  Its public id.
     */
    public function find(string $publicId): ?EventChangeRequest
    {
        return EventChangeRequest::query()->where('public_id', $publicId)->first();
    }

    /**
     * The request each of some classes has waiting, in one statement for all of them, made however few
     * they are, so a page of the calendar costs the same whichever of its classes the caller may be told of.
     *
     * @param  list<int>  $eventKeys  The classes' row keys.
     * @return array<int, EventChangeRequest> By the classes' row keys; none for a class with none waiting.
     */
    public function pendingOf(array $eventKeys): array
    {
        $pending = [];
        foreach (EventChangeRequest::query()->whereIn('event_id', $eventKeys)->where('state', EventChangeRequestState::Pending->value)->get() as $request) {
            $pending[$request->event_id] = $request;
        }

        return $pending;
    }

    /**
     * The query of every request waiting, the oldest first.
     *
     * @return Builder<EventChangeRequest>
     */
    public function pending(): Builder
    {
        return EventChangeRequest::query()->where('state', EventChangeRequestState::Pending->value)->orderBy('created_at')->orderBy('id');
    }

    /**
     * One page of requests, newest first: of one class or of every class, of one person's asking or
     * anyone's, of one state or any.
     *
     * @param  ?Event  $event  Only this class's; null for every class's.
     * @param  ?int  $askedBy  Only those this person asked, by their row key; null for anyone's.
     * @param  ?EventChangeRequestState  $state  Only those in this state; null for any.
     * @param  PageRequest  $page  The page.
     * @return Page<EventChangeRequest>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(?Event $event, ?int $askedBy, ?EventChangeRequestState $state, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $this->listQuery($event?->id, $askedBy, $state);

        /** @var Page<EventChangeRequest>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * Where a request stands in the list of its class's requests (docs/design.md ADM-1): the requests before
     * and after it, its place and the total, as {@see listQuery()} lists them for a page of that list, so
     * nothing is filtered after the rows are read and the place shows no request the list would not.
     *
     * @param  EventChangeRequest  $request  The request.
     * @param  ?int  $askedBy  Only those this person asked, by their row key; null for anyone's.
     * @return Neighbors<EventChangeRequest>
     */
    public function neighbors(EventChangeRequest $request, ?int $askedBy): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($request->event_id, $askedBy, null);

        /** @var Neighbors<EventChangeRequest> */
        return $this->pager->neighbors($query, $request);
    }

    /**
     * The list of requests, as a page of it and a request's neighbors both read it, the newest first by row
     * key, which holds no null and makes the order total.
     *
     * @param  ?int  $eventKey  Only this class's, by its row key; null for every class's.
     * @param  ?int  $askedBy  Only those this person asked, by their row key; null for anyone's.
     * @param  ?EventChangeRequestState  $state  Only those in this state; null for any.
     * @return Builder<EventChangeRequest>
     */
    private function listQuery(?int $eventKey, ?int $askedBy, ?EventChangeRequestState $state): Builder
    {
        $query = EventChangeRequest::query()->orderByDesc('id');
        if ($eventKey !== null) {
            $query->where('event_id', $eventKey);
        }
        if ($askedBy !== null) {
            $query->where('requested_by_person_id', $askedBy);
        }
        if ($state !== null) {
            $query->where('state', $state->value);
        }

        return $query;
    }
}
