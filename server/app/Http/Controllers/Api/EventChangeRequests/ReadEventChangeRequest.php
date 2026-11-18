<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventChangeRequests;

use App\Contracts\People\PersonRecords;
use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Http\Resources\EventChangeRequests\EventChangeRequest;
use App\Models\EventChangeRequests\EventChangeRequest as EventChangeRequestRecord;
use App\Services\EventChangeRequests\EventChangeRequestAnswers;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read one request to move or cancel a class (docs/design.md EVT-11), as the lists answer it: to an admin
 * who reads every request, and to the instructor who asked it. Anyone else, another instructor of the
 * class among them, is answered as for an id that names nothing.
 */
final readonly class ReadEventChangeRequest
{
    /**
     * @param  EventChangeRequestAnswers  $answers  The answer.
     * @param  PermissionAnswer  $permissions  Whether the caller reads every request.
     * @param  PersonRecords  $people  The caller's person.
     */
    public function __construct(
        private EventChangeRequestAnswers $answers,
        private PermissionAnswer $permissions,
        private PersonRecords $people,
    ) {}

    /**
     * The request.
     *
     * @param  Request  $request  The call, which carries nothing.
     * @param  EventChangeRequestRecord  $eventChangeRequestId  The request the path names.
     * @return EventChangeRequest|Refusal A refusal with code `notFound` for a request the caller neither
     *                                    reads among every one nor asked.
     */
    public function __invoke(Request $request, EventChangeRequestRecord $eventChangeRequestId): EventChangeRequest|Refusal
    {
        $caller = Caller::of($request);
        if ($this->permissions->holdsForEveryRecord($caller, Permission::EventsChangeRequestView) !== true) {
            $signedIn = $caller->signedInPersonId();
            $person = $signedIn === null ? null : $this->people->find($signedIn->value);
            if ($person === null || $person->id !== $eventChangeRequestId->requested_by_person_id) {
                return StandardRefusals::notFound();
            }
        }

        return $this->answers->of([$eventChangeRequestId])[0];
    }
}
