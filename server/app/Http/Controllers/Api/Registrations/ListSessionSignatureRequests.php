<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Registrations\SignatureRequestList;
use App\Models\Sessions\Session;
use App\Services\Registrations\SessionSignatureRequestsInclude;
use App\Support\Refusal;

/**
 * List a session's signature requests (docs/design.md AGR-6), newest first, each with where it stands, whom
 * it is for and who made it: to an instructor of the session and an admin who reads its roster. The read of the
 * session gives the first page as its include `signatureRequests`.
 */
final readonly class ListSessionSignatureRequests
{
    /**
     * @param  SessionSignatureRequestsInclude  $requests  The page, as the read of the session's include builds it.
     */
    public function __construct(
        private SessionSignatureRequestsInclude $requests,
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
        return $this->requests->page($sessionId, $request->page());
    }
}
