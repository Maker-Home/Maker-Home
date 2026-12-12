<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventChangeRequests;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\EventChangeRequests\RequestEventChangeRequest;
use App\Http\Resources\EventChangeRequests\EventChangeRequest;
use App\Models\Events\Event;
use App\Services\EventChangeRequests\EventChangeRequestResources;
use App\Services\EventChangeRequests\EventChangeRequests;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Ask for a class one teaches to be moved or canceled (docs/design.md EVT-11): an instructor of the class,
 * while their right over it holds, says what is wanted and why. While nobody is signed up for the class,
 * the move or the cancel is made at once and the answer is the request approved, made automatically.
 * Otherwise the request waits in the events role's list, and one request of a class waits at a time.
 */
final readonly class RequestEventChange
{
    /**
     * @param  EventChangeRequests  $requests  Makes the request.
     * @param  EventChangeRequestResources  $resources  The answer.
     * @param  PersonRepository  $people  Who asks.
     * @param  Authorizer  $permissions  Whether the caller may read every event, for the words of a double booking.
     */
    public function __construct(
        private EventChangeRequests $requests,
        private EventChangeRequestResources $resources,
        private PersonRepository $people,
        private Authorizer $permissions,
    ) {}

    /**
     * Ask.
     *
     * @param  RequestEventChangeRequest  $request  What is asked, and why.
     * @param  Event  $eventId  The class the path names.
     * @return EventChangeRequest|Refusal|RefusalResponse A refusal: `noCredential` for a caller who is neither a person signed in nor a key on record;
     *                                                    `permissionMissing` for a person taken off
     *                                                    the class meanwhile; `changeRequestPending`, carrying the request waiting;
     *                                                    `eventCanceled`; `eventEnded`; `invalidArgument` for a move that
     *                                                    changes nothing, meetings at fault or a reason left out where
     *                                                    one is needed; `unknownReference` for an area or a meeting not on
     *                                                    record; `areaClash` for a move made at once into an area held then,
     *                                                    naming the other event where the caller may read it;
     *                                                    `overLimit` with `Retry-After` for a change made at once past
     *                                                    the classes the caller schedules in a day.
     */
    public function __invoke(RequestEventChangeRequest $request, Event $eventId): EventChangeRequest|Refusal|RefusalResponse
    {
        $caller = Caller::of($request);
        $signedIn = $caller->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $made = $this->requests->request($eventId, $by, $request->ask(), fn (): bool => $this->permissions->checkAllRecords($caller, Permission::EventsEventView) === true);
        if ($made instanceof Refusal && $made->code === RefusalCode::PermissionMissing && $made->permission === Permission::EventsEventChangeRequestMineCreate) {
            // A person taken off the class since the permission step: refused at the records, and counted as that step counts it.
            return RecordPermissions::notPermitted($request, Permission::EventsEventChangeRequestMineCreate);
        }

        return $made instanceof Refusal || $made instanceof RefusalResponse ? $made : $this->resources->of([$made])[0];
    }
}
