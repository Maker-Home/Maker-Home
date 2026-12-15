<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionChangeRequests;

use App\Http\Resources\SessionChangeRequests\SessionChangeRequest;
use App\Models\SessionChangeRequests\SessionChangeRequest as SessionChangeRequestRecord;
use App\Services\Permissions\RecordPermissions;
use App\Services\SessionChangeRequests\SessionChangeRequestResources;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read one request to move or cancel a session (docs/design.md EVT-11), as the lists answer it: to an admin
 * who reads every request, and to the instructor who asked it. Anyone else, another instructor of the
 * session among them, is refused exactly as an id that names nothing is refused them (SEC-10): no permission
 * they lack is told apart from a request that is not there.
 */
final readonly class ReadSessionChangeRequest
{
    /**
     * @param  SessionChangeRequestResources  $resources  The answer, and who it is given to.
     * @param  RecordPermissions  $records  Refuses a request the caller did not ask as one that does not exist.
     */
    public function __construct(private SessionChangeRequestResources $resources, private RecordPermissions $records) {}

    /**
     * The request.
     *
     * @param  Request  $request  The call, which carries nothing.
     * @param  SessionChangeRequestRecord  $sessionChangeRequestId  The request the path names.
     * @return SessionChangeRequest|Refusal A refusal with code `permissionMissing` for a request the caller
     *                                      neither reads among every one nor asked, as for an id of none.
     */
    public function __invoke(Request $request, SessionChangeRequestRecord $sessionChangeRequestId): SessionChangeRequest|Refusal
    {
        return $this->resources->read($sessionChangeRequestId, Caller::of($request)) ?? $this->records->asMissing($request, 'sessionChangeRequestId');
    }
}
