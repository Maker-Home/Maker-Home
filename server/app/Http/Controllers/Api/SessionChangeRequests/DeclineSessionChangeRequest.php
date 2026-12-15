<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionChangeRequests;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\SessionChangeRequests\DeclineSessionChangeRequestRequest;
use App\Http\Resources\SessionChangeRequests\SessionChangeRequest;
use App\Models\SessionChangeRequests\SessionChangeRequest as SessionChangeRequestRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\SessionChangeRequests\SessionChangeRequestResources;
use App\Services\SessionChangeRequests\SessionChangeRequests;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Decline a request to move or cancel a session (docs/design.md EVT-11), with words the instructor is told.
 * Nothing of the session changes. It is decided by a caller who also holds what the move or the cancel
 * itself asks. An integration key given the permissions declines one, and the request records the key as
 * who decided it (API-22); until the migration that keeps it has run, a key is refused as unavailable.
 */
final readonly class DeclineSessionChangeRequest
{
    /**
     * @param  SessionChangeRequests  $requests  Declines it.
     * @param  SessionChangeRequestResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who declines it: the caller's person, or an integration key.
     * @param  Authorizer  $permissions  Whether the caller may move or cancel a session.
     * @param  KeyColumns  $keyColumns  Whether the records a decision writes keep the key yet.
     */
    public function __construct(
        private SessionChangeRequests $requests,
        private SessionChangeRequestResources $resources,
        private ActedByCaller $actors,
        private Authorizer $permissions,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Decline it.
     *
     * @param  DeclineSessionChangeRequestRequest  $request  Why.
     * @param  SessionChangeRequestRecord  $sessionChangeRequestId  The request the path names.
     * @return SessionChangeRequest|Refusal A refusal: `permissionMissing` for a caller who may not move or
     *                                      cancel a class; `changeRequestDecided`; `unavailable` for a key
     *                                      while the update that keeps it has not run.
     */
    public function __invoke(DeclineSessionChangeRequestRequest $request, SessionChangeRequestRecord $sessionChangeRequestId): SessionChangeRequest|Refusal
    {
        $caller = Caller::of($request);
        $manages = $this->permissions->checkOperation($caller, Permission::EventsSessionEdit);
        if ($manages instanceof Refusal) {
            return $manages;
        }
        $by = $this->actors->signedIn($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'decline requests to change classes', ['session_change_requests.decided_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $declined = $this->requests->decline($sessionChangeRequestId, $by, $request->reason());

        return $declined instanceof Refusal ? $declined : $this->resources->of([$declined])[0];
    }
}
