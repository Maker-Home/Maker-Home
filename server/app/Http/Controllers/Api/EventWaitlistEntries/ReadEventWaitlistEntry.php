<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventWaitlistEntries;

use App\Http\Resources\Registrations\WaitlistEntry;
use App\Models\Registrations\EventWaitlistEntry;
use App\Services\Registrations\WaitlistResources;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read a place on an event's waitlist (docs/design.md EVT-31): its person's own, by its link, or any for a
 * role that manages events; one the caller may not reach is refused exactly as an id that names nothing is
 * refused them (SEC-10). Where it stands and its
 * place in line are worked out now.
 */
final readonly class ReadEventWaitlistEntry
{
    /**
     * @param  WaitlistResources  $resources  The answer.
     */
    public function __construct(private WaitlistResources $resources) {}

    /**
     * The place.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  EventWaitlistEntry  $eventWaitlistEntryId  The place the path names.
     */
    public function __invoke(Request $request, EventWaitlistEntry $eventWaitlistEntryId): WaitlistEntry
    {
        return $this->resources->read($eventWaitlistEntryId, Caller::of($request));
    }
}
