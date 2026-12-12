<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventChangeRequests;

use App\Http\Resources\EventChangeRequests\EventChangeRequest;
use App\Models\EventChangeRequests\EventChangeRequest as EventChangeRequestRecord;
use App\Services\EventChangeRequests\EventChangeRequestResources;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read one request to move or cancel a class (docs/design.md EVT-11), as the lists answer it: to an admin
 * who reads every request, and to the instructor who asked it. Anyone else, another instructor of the
 * class among them, is refused exactly as an id that names nothing is refused them (SEC-10): no permission
 * they lack is told apart from a request that is not there.
 */
final readonly class ReadEventChangeRequest
{
    /**
     * @param  EventChangeRequestResources  $resources  The answer, and who it is given to.
     * @param  RecordPermissions  $records  Refuses a request the caller did not ask as one that does not exist.
     */
    public function __construct(private EventChangeRequestResources $resources, private RecordPermissions $records) {}

    /**
     * The request.
     *
     * @param  Request  $request  The call, which carries nothing.
     * @param  EventChangeRequestRecord  $eventChangeRequestId  The request the path names.
     * @return EventChangeRequest|Refusal A refusal with code `permissionMissing` for a request the caller
     *                                    neither reads among every one nor asked, as for an id of none.
     */
    public function __invoke(Request $request, EventChangeRequestRecord $eventChangeRequestId): EventChangeRequest|Refusal
    {
        return $this->resources->read($eventChangeRequestId, Caller::of($request)) ?? $this->records->asMissing($request, 'eventChangeRequestId');
    }
}
