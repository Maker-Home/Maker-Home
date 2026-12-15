<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Agreements;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Registrations\SignatureRequestList;
use App\Models\People\Person;
use App\Services\Registrations\PersonSignatureRequestsInclude;
use App\Support\Refusal;

/**
 * List the signature requests made for a person at onboarding (docs/design.md MEM-22, AGR-6), never a
 * session's, newest first, each with where it stands, how it was sent and who made it: to an admin who
 * records paper signatures for the person. Its first page is also an include of the person's read,
 * `signatureRequests`, whose cursor this list goes on from. A person the caller may not see is answered
 * not found, exactly as an id that names nobody (R129).
 */
final readonly class ListPersonSignatureRequests
{
    /**
     * @param  PersonSignatureRequestsInclude  $requests  Builds a page, as the include of the person's read does.
     */
    public function __construct(private PersonSignatureRequestsInclude $requests) {}

    /**
     * One page of the requests made for the person.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return SignatureRequestList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): SignatureRequestList|Refusal
    {
        $page = $this->requests->page($personId, $request->page());

        return $page instanceof Refusal ? $page : new SignatureRequestList($page->items, $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
