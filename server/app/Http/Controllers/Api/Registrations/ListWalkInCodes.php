<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Registrations\WalkInCodeList;
use App\Models\Sessions\Session;
use App\Services\Registrations\WalkInCodeResources;
use App\Services\Registrations\WalkInCodes;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List a session's walk-in codes (docs/design.md EVT-40), newest first, each with where it stands, who made
 * it and the registrations made with it once used: to an instructor of the session and an admin who reads its
 * roster.
 */
final readonly class ListWalkInCodes
{
    /**
     * @param  WalkInCodes  $codes  The codes.
     * @param  WalkInCodeResources  $resources  The answer for each.
     */
    public function __construct(
        private WalkInCodes $codes,
        private WalkInCodeResources $resources,
    ) {}

    /**
     * One page of the session's codes.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Session  $sessionId  The session the path names.
     * @return WalkInCodeList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Session $sessionId): WalkInCodeList|Refusal
    {
        $page = $this->codes->page($sessionId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new WalkInCodeList($this->resources->listed($page->items, Caller::of($request), $sessionId), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
