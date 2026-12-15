<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionWaitlistEntries;

use App\Http\Resources\Registrations\WaitlistEntry;
use App\Models\Registrations\SessionWaitlistEntry;
use App\Services\Registrations\WaitlistResources;
use App\Support\Api\Caller;
use Illuminate\Http\Request;

/**
 * Read a place on a session's waitlist (docs/design.md EVT-31): its person's own, by its link, or any for a
 * role that manages events; one the caller may not reach is refused exactly as an id that names nothing is
 * refused them (SEC-10). Where it stands and its
 * place in line are worked out now.
 */
final readonly class ReadSessionWaitlistEntry
{
    /**
     * @param  WaitlistResources  $resources  The answer.
     */
    public function __construct(private WaitlistResources $resources) {}

    /**
     * The place.
     *
     * @param  Request  $request  The request, which names the caller.
     * @param  SessionWaitlistEntry  $sessionWaitlistEntryId  The place the path names.
     */
    public function __invoke(Request $request, SessionWaitlistEntry $sessionWaitlistEntryId): WaitlistEntry
    {
        return $this->resources->read($sessionWaitlistEntryId, Caller::of($request));
    }
}
