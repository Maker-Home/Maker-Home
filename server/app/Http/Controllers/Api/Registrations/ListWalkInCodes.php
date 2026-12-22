<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Registrations\WalkInCodeList;
use App\Models\Sessions\Session;
use App\Services\Registrations\WalkInCodesInclude;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List a session's walk-in codes (docs/design.md EVT-40), newest first, each with where it stands, who made
 * it and the registrations made with it once used: to an instructor of the session and an admin who reads its
 * roster. The read of the session gives the first page as its include `walkInCodes`.
 */
final readonly class ListWalkInCodes
{
    /**
     * @param  WalkInCodesInclude  $codes  The page, as the read of the session's include builds it.
     */
    public function __construct(
        private WalkInCodesInclude $codes,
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
        return $this->codes->page($sessionId, $request->page(), Caller::of($request));
    }
}
