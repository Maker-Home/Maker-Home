<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventChangeRequests;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\EventChangeRequests\DeclineEventChangeRequestRequest;
use App\Http\Resources\EventChangeRequests\EventChangeRequest;
use App\Models\EventChangeRequests\EventChangeRequest as EventChangeRequestRecord;
use App\Services\EventChangeRequests\EventChangeRequestAnswers;
use App\Services\EventChangeRequests\EventChangeRequests;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Decline a request to move or cancel a class (docs/design.md EVT-11), with words the instructor is told.
 * Nothing of the class changes. It is decided by a caller who also holds what the move or the cancel
 * itself asks. An integration key given the permissions declines one, and the request records the key as
 * who decided it (API-22); until the migration that keeps it has run, a key is refused as unavailable.
 */
final readonly class DeclineEventChangeRequest
{
    /**
     * @param  EventChangeRequests  $requests  Declines it.
     * @param  EventChangeRequestAnswers  $answers  The answer.
     * @param  ActedByCaller  $actors  Who declines it: the caller's person, or an integration key.
     * @param  PermissionAnswer  $permissions  Whether the caller may move or cancel a class.
     * @param  KeyColumns  $keyColumns  Whether the records a decision writes keep the key yet.
     */
    public function __construct(
        private EventChangeRequests $requests,
        private EventChangeRequestAnswers $answers,
        private ActedByCaller $actors,
        private PermissionAnswer $permissions,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Decline it.
     *
     * @param  DeclineEventChangeRequestRequest  $request  Why.
     * @param  EventChangeRequestRecord  $eventChangeRequestId  The request the path names.
     * @return EventChangeRequest|Refusal A refusal: `permissionMissing` for a caller who may not move or
     *                                    cancel a class; `changeRequestDecided`; `unavailable` for a key
     *                                    while the update that keeps it has not run.
     */
    public function __invoke(DeclineEventChangeRequestRequest $request, EventChangeRequestRecord $eventChangeRequestId): EventChangeRequest|Refusal
    {
        $caller = Caller::of($request);
        $manages = $this->permissions->forOperation($caller, Permission::EventsEventManage);
        if ($manages instanceof Refusal) {
            return $manages;
        }
        $by = $this->actors->signedIn($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'decline requests to change classes', ['event_change_requests.decided_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $declined = $this->requests->decline($eventChangeRequestId, $by, $request->reason());

        return $declined instanceof Refusal ? $declined : $this->answers->of([$declined])[0];
    }
}
