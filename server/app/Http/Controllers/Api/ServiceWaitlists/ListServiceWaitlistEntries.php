<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\ServiceWaitlists;

use App\Http\Requests\ServiceWaitlists\ListServiceWaitlistEntriesRequest;
use App\Http\Resources\ServiceWaitlists\ServiceWaitlistEntryList;
use App\Models\Services\Service;
use App\Services\Services\ServiceWaitlistAnswers;
use App\Services\Services\ServiceWaitlistReader;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * List the entries on the waitlist of an extra service, for admins (docs/design.md SVC-10): the admin's
 * waitlist page of a service calls it. In line order, the first to join first, in one state or all, each
 * with its position, its offer and the offers it let run out. An entry whose person the caller may not see
 * is left out.
 */
final readonly class ListServiceWaitlistEntries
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
     * One page of the entries.
     *
     * @param  ListServiceWaitlistEntriesRequest  $request  The state and the page.
     * @param  Service  $serviceId  The service the path named.
     * @return ServiceWaitlistEntryList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(ListServiceWaitlistEntriesRequest $request, Service $serviceId): ServiceWaitlistEntryList|Refusal
    {
        $page = $this->reader->page($serviceId, null, $request->state(), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new ServiceWaitlistEntryList($this->answers->of($page->items, Caller::of($request)), $page->nextCursor);
    }
}
