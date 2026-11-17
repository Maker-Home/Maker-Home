<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ServiceWaitlists;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\ServiceWaitlists\ServiceWaitlistEntryList;
use App\Models\People\Person;
use App\Services\Services\ServiceWaitlistAnswers;
use App\Services\Services\ServiceWaitlistReader;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List a person's entries on the waitlists of extra services (docs/design.md SVC-10, POR-6), newest first,
 * ended ones included: the portal's Services page calls it to show where the member is in line and the
 * offer they hold. A member reads their own, the person who pays for them theirs, and a household's adult
 * those of its people; who else may is the permission function's (PRM-15). A person the caller may not be
 * given is answered not found, as an id that names nobody (R129).
 */
final readonly class ListPersonServiceWaitlistEntries
{
    /**
     * @param  ServiceWaitlistReader  $reader  The entries.
     * @param  ServiceWaitlistAnswers  $answers  The answer for each.
     */
    public function __construct(
        private ServiceWaitlistReader $reader,
        private ServiceWaitlistAnswers $answers,
    ) {}

    /**
     * One page of the person's entries.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Person  $personId  The person the path named.
     * @return ServiceWaitlistEntryList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Person $personId): ServiceWaitlistEntryList|Refusal
    {
        $page = $this->reader->page(null, $personId, null, $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ServiceWaitlistEntryList($this->answers->of($page->items, Caller::of($request)), $page->nextCursor);
    }
}
