<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventChangeRequests;

use App\Contracts\People\PersonRepository;
use App\Http\Resources\EventChangeRequests\EventChangeRequest as EventChangeRequestResource;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Services\EventChangeRequests\EventChangeRequestResources;
use App\Services\EventChangeRequests\EventChangeRequests;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Withdraw a request to move or cancel a class (docs/design.md EVT-11): the instructor who asked takes it
 * back while it waits, and it leaves the events role's list. A request another instructor of the class
 * asked is refused exactly as one that is not there is refused them (SEC-10). The answer is the request as its read gives it, withdrawn, with
 * its new tag.
 */
final readonly class WithdrawEventChangeRequest
{
    /**
     * @param  EventChangeRequests  $requests  Withdraws it.
     * @param  PersonRepository  $people  Who withdraws it.
     * @param  EventChangeRequestResources  $resources  The answer.
     * @param  RecordPermissions  $records  Refuses a request another person asked as one that does not exist.
     */
    public function __construct(
        private EventChangeRequests $requests,
        private PersonRepository $people,
        private EventChangeRequestResources $resources,
        private RecordPermissions $records,
    ) {}

    /**
     * Withdraw it.
     *
     * @param  Request  $request  The call, which carries nothing.
     * @param  EventChangeRequest  $eventChangeRequestId  The request the path names.
     * @return EventChangeRequestResource|Refusal The request, withdrawn; a refusal with code `noCredential` for a caller who is neither a person signed in nor a key on record;
     *                                            `permissionMissing`
     *                                            for a request another person asked, as for an id of none;
     *                                            `changeRequestDecided` for one no longer waiting.
     */
    public function __invoke(Request $request, EventChangeRequest $eventChangeRequestId): EventChangeRequestResource|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        if ($eventChangeRequestId->requested_by_person_id !== $by->id) {
            return $this->records->asMissing($request, 'eventChangeRequestId');
        }
        $withdrawn = $this->requests->withdraw($eventChangeRequestId, $by);

        return $withdrawn instanceof Refusal ? $withdrawn : $this->resources->of([$withdrawn])[0];
    }
}
