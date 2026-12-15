<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionWaitlistEntries;

use App\Http\Requests\Registrations\ListWaitlistEntriesRequest;
use App\Http\Resources\Registrations\WaitlistEntryList;
use App\Models\Sessions\Session;
use App\Services\Registrations\RegistrationChecks;
use App\Services\Registrations\WaitlistReader;
use App\Services\Registrations\WaitlistResources;
use App\Support\Refusal;

/**
 * List the places on a session's waitlist, for admins (docs/design.md EVT-31): by joining, in one state or
 * all, each with its address and its missed offers.
 */
final readonly class ListSessionWaitlistEntries
{
    /**
     * @param  WaitlistReader  $reader  The places.
     * @param  WaitlistResources  $resources  The answer for each.
     * @param  RegistrationChecks  $checks  Whether the session still takes registrations.
     */
    public function __construct(
        private WaitlistReader $reader,
        private WaitlistResources $resources,
        private RegistrationChecks $checks,
    ) {}

    /**
     * One page of the places.
     *
     * @param  ListWaitlistEntriesRequest  $request  The state and the page.
     * @param  Session  $sessionId  The session the path named.
     * @return WaitlistEntryList|Refusal A refusal with code `invalidArgument` for a cursor this list did not give.
     */
    public function __invoke(ListWaitlistEntriesRequest $request, Session $sessionId): WaitlistEntryList|Refusal
    {
        $page = $this->reader->page($sessionId, null, $request->state(), $this->checks->openRefusal($sessionId) === null ? [] : [$sessionId->id], $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        return new WaitlistEntryList($this->resources->of($page->items, true, true), $page->nextCursor, $page->previousCursor, $page->totalSize, $page->totalSizeIsMore);
    }
}
