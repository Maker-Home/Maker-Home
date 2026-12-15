<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Registrations\SignatureRequestList;
use App\Models\Sessions\Session;
use App\Services\Registrations\SignatureRequestResources;
use App\Services\Registrations\SignatureRequests;
use App\Support\Refusal;

/**
 * List a session's signature requests (docs/design.md AGR-6), newest first, each with where it stands, whom
 * it is for and who made it: to an instructor of the session and an admin who reads its roster.
 */
final readonly class ListSessionSignatureRequests
{
    /**
     * @param  SignatureRequests  $requests  The requests.
     * @param  SignatureRequestResources  $resources  The answer for each.
     */
    public function __construct(
        private SignatureRequests $requests,
        private SignatureRequestResources $resources,
    ) {}

    /**
     * One page of the class's requests.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Session  $sessionId  The session the path names.
     * @return SignatureRequestList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Session $sessionId): SignatureRequestList|Refusal
    {
        $page = $this->requests->page($sessionId, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new SignatureRequestList($this->resources->of($page->items), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
