<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionRequests;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\SessionRequests\ListSessionRequestsRequest;
use App\Http\Resources\SessionRequests\SessionRequestList;
use App\Services\Programs\Programs;
use App\Services\SessionRequests\SessionRequestAuthorization;
use App\Services\SessionRequests\SessionRequestReader;
use App\Services\SessionRequests\SessionRequestResources;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List every session request (EVT-17), newest first, for an admin who runs events: the asks for a program
 * and the suggestions, filtered by program, status, or whether each is a suggestion. A steward whose holding
 * is limited to an area is given the suggestions that name an area under it, and nothing else (PRM-5). A
 * program named by no program on record lists nothing.
 */
final readonly class ListSessionRequests
{
    /**
     * @param  SessionRequestReader  $reader  The requests.
     * @param  SessionRequestResources  $resources  The answer for each.
     * @param  Programs  $programs  The program a filter names.
     * @param  SessionRequestAuthorization  $authorization  What a limited caller reaches.
     */
    public function __construct(
        private SessionRequestReader $reader,
        private SessionRequestResources $resources,
        private Programs $programs,
        private SessionRequestAuthorization $authorization,
    ) {}

    /**
     * One page of the requests.
     *
     * @param  ListSessionRequestsRequest  $request  The filters and the page.
     * @return SessionRequestList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListSessionRequestsRequest $request): SessionRequestList|Refusal
    {
        $programId = $request->programId();
        $page = $this->reader->page(null, $programId === null ? null : ($this->programs->record($programId)->id ?? 0), $request->status(), $request->suggestion(), $request->page(), $this->authorization->areaKeys(Caller::of($request), Permission::EventsSessionRequestView));
        if ($page instanceof Refusal) {
            return $page;
        }

        return new SessionRequestList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
