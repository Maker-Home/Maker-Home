<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\IdentityChecks;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\IdentityChecks\IdentityCheck;
use App\Models\People\Person;
use App\Services\IdentityChecks\PersonIdentityChecksInclude;
use App\Support\Api\Page;
use App\Support\Refusal;

/**
 * List a person's identity checks (docs/design.md MEM-18, SEC-35): an admin's page of a person shows that
 * the person's ID was checked, and the person's own Sign-in and security page shows it to them, each
 * going on from the first page that the person's read gives in its include `identityChecks`. Each check's
 * type of document, who checked it, where the caller may see their name, and when; the newest first.
 * Never an image. A person the caller may not see is answered not found, exactly as an id that names
 * nobody (R129).
 */
final readonly class ListIdentityChecks
{
    /**
     * @param  PersonIdentityChecksInclude  $checks  Builds the page, as the include does.
     */
    public function __construct(private PersonIdentityChecksInclude $checks) {}

    /**
     * One page of the person's checks.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return Page<IdentityCheck>|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): Page|Refusal
    {
        return $this->checks->page($personId, $request->page());
    }
}
