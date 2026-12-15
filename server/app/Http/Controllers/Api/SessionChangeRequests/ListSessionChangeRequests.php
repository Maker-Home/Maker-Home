<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionChangeRequests;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\SessionChangeRequests\SessionChangeRequestList;
use App\Models\Sessions\Session;
use App\Services\SessionChangeRequests\SessionChangeRequestReader;
use App\Services\SessionChangeRequests\SessionChangeRequestResources;
use App\Services\SessionChangeRequests\SessionChangeRequestVisibility;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List the requests to move or cancel one session (docs/design.md EVT-11), newest first: every one to an
 * admin who runs events, and to an instructor of the session only those they asked ({@see SessionChangeRequestVisibility}).
 */
final readonly class ListSessionChangeRequests
{
    /**
     * @param  SessionChangeRequestReader  $reader  The requests.
     * @param  SessionChangeRequestResources  $resources  The answer for each.
     * @param  SessionChangeRequestVisibility  $visibility  Whose requests the caller is given.
     */
    public function __construct(
        private SessionChangeRequestReader $reader,
        private SessionChangeRequestResources $resources,
        private SessionChangeRequestVisibility $visibility,
    ) {}

    /**
     * One page of the class's requests.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Session  $sessionId  The class the path names.
     * @return SessionChangeRequestList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Session $sessionId): SessionChangeRequestList|Refusal
    {
        $page = $this->reader->page($sessionId, $this->visibility->askedBy(Caller::of($request)), null, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new SessionChangeRequestList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
