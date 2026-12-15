<?php

declare(strict_types=1);

namespace App\Services\SessionChangeRequests;

use App\Enums\SessionChangeRequests\SessionChangeRequestState;
use App\Models\SessionChangeRequests\SessionChangeRequest;
use App\Models\Sessions\Session;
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
final readonly class SessionChangeRequestReader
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
    public function find(string $publicId): ?SessionChangeRequest
    {
        return SessionChangeRequest::query()->where('public_id', $publicId)->first();
    }

    /**
     * The request each of some classes has waiting, in one statement for all of them, made however few
     * they are, so a page of the calendar costs the same whichever of its classes the caller may be told of.
     *
     * @param  list<int>  $sessionKeys  The classes' row keys.
     * @return array<int, SessionChangeRequest> By the classes' row keys; none for a class with none waiting.
     */
    public function pendingOf(array $sessionKeys): array
    {
        $pending = [];
        foreach (SessionChangeRequest::query()->whereIn('session_id', $sessionKeys)->where('state', SessionChangeRequestState::Pending->value)->get() as $request) {
            $pending[$request->session_id] = $request;
        }

        return $pending;
    }

    /**
     * The query of every request waiting, the oldest first.
     *
     * @return Builder<SessionChangeRequest>
     */
    public function pending(): Builder
    {
        return SessionChangeRequest::query()->where('state', SessionChangeRequestState::Pending->value)->orderBy('created_at')->orderBy('id');
    }

    /**
     * One page of requests, newest first: of one class or of every class, of one person's asking or
     * anyone's, of one state or any.
     *
     * @param  ?Session  $session  Only this class's; null for every class's.
     * @param  ?int  $askedBy  Only those this person asked, by their row key; null for anyone's.
     * @param  ?SessionChangeRequestState  $state  Only those in this state; null for any.
     * @param  PageRequest  $page  The page.
     * @return Page<SessionChangeRequest>|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function page(?Session $session, ?int $askedBy, ?SessionChangeRequestState $state, PageRequest $page): Page|Refusal
    {
        /** @var Builder<Model> $paged The pager takes any model's query. */
        $paged = $this->listQuery($session?->id, $askedBy, $state);

        /** @var Page<SessionChangeRequest>|Refusal */
        return $this->pager->page($paged, $page);
    }

    /**
     * Where a request stands in the list of its class's requests (docs/design.md ADM-1): the requests before
     * and after it, its place and the total, as {@see listQuery()} lists them for a page of that list, so
     * nothing is filtered after the rows are read and the place shows no request the list would not.
     *
     * @param  SessionChangeRequest  $request  The request.
     * @param  ?int  $askedBy  Only those this person asked, by their row key; null for anyone's.
     * @return Neighbors<SessionChangeRequest>
     */
    public function neighbors(SessionChangeRequest $request, ?int $askedBy): Neighbors
    {
        /** @var Builder<Model> $query The pager takes any model's query. */
        $query = $this->listQuery($request->session_id, $askedBy, null);

        /** @var Neighbors<SessionChangeRequest> */
        return $this->pager->neighbors($query, $request);
    }

    /**
     * The list of requests, as a page of it and a request's neighbors both read it, the newest first by row
     * key, which holds no null and makes the order total.
     *
     * @param  ?int  $sessionKey  Only this class's, by its row key; null for every class's.
     * @param  ?int  $askedBy  Only those this person asked, by their row key; null for anyone's.
     * @param  ?SessionChangeRequestState  $state  Only those in this state; null for any.
     * @return Builder<SessionChangeRequest>
     */
    private function listQuery(?int $sessionKey, ?int $askedBy, ?SessionChangeRequestState $state): Builder
    {
        $query = SessionChangeRequest::query()->orderByDesc('id');
        if ($sessionKey !== null) {
            $query->where('session_id', $sessionKey);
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
