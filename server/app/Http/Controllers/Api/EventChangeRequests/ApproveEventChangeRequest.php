<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventChangeRequests;

use App\Contracts\Authorizer;
use App\Enums\Catalogue\Permission;
use App\Http\Requests\EventChangeRequests\DecideEventChangeRequestRequest;
use App\Http\Resources\EventChangeRequests\EventChangeRequest;
use App\Models\EventChangeRequests\EventChangeRequest as EventChangeRequestRecord;
use App\Services\EventChangeRequests\EventChangeRequestResources;
use App\Services\EventChangeRequests\EventChangeRequests;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Approve a request to move or cancel a class (docs/design.md EVT-8, EVT-11, EVT-25): the move or the
 * cancel is made as an admin's own is, everyone registered is told and refunds are made where owed, and the
 * instructor is told it is done. A move to a time its area is held is answered as a double booking, and
 * made only where the admin says to make it anyway. The admin may give the words everyone registered is
 * told. It is decided by a caller who also holds what the move or the cancel itself asks. An integration key
 * given the permissions approves one, and the request records the key as who decided it, and an approved
 * cancel's registrations, refunds and voids the key as who canceled them (API-22); until the migrations
 * that keep it have run, a key is refused as unavailable.
 */
final readonly class ApproveEventChangeRequest
{
    /**
     * @param  EventChangeRequests  $requests  Approves it.
     * @param  EventChangeRequestResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who approves it: the caller's person, or an integration key.
     * @param  Authorizer  $permissions  Whether the caller may make the move or the cancel itself.
     * @param  KeyColumns  $keyColumns  Whether the records a decision writes keep the key yet.
     */
    public function __construct(
        private EventChangeRequests $requests,
        private EventChangeRequestResources $resources,
        private ActedByCaller $actors,
        private Authorizer $permissions,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Approve it.
     *
     * @param  DecideEventChangeRequestRequest  $request  Whether a double booking is made, and the words.
     * @param  EventChangeRequestRecord  $eventChangeRequestId  The request the path names.
     * @return EventChangeRequest|Refusal A refusal: `permissionMissing` for a caller who may not move or
     *                                    cancel a class; `unavailable` for a key while the update that keeps
     *                                    it has not run; `changeRequestDecided`; `areaClash`; `eventEnded`;
     *                                    `eventCanceled`; `invalidArgument`, `unknownReference` or
     *                                    `meetingHasAttendance` for a move the class can no longer take,
     *                                    each naming no field.
     */
    public function __invoke(DecideEventChangeRequestRequest $request, EventChangeRequestRecord $eventChangeRequestId): EventChangeRequest|Refusal
    {
        $caller = Caller::of($request);
        $manages = $this->permissions->checkOperation($caller, Permission::EventsEventEdit);
        if ($manages instanceof Refusal) {
            return $manages;
        }
        $by = $this->actors->signedIn($caller);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'approve requests to change classes', ['event_change_requests.decided_by_integration_key_id', 'event_registrations.canceled_by_integration_key_id', 'refund_orders.ordered_by_integration_key_id', 'refunds.made_by_integration_key_id', 'refund_orders.confirmed_by_integration_key_id', 'invoice_adjustments.made_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $approved = $this->requests->approve($eventChangeRequestId, $by, $request->allowDoubleBooking(), $request->reason());

        return $approved instanceof Refusal ? $approved : $this->resources->of([$approved])[0];
    }
}
