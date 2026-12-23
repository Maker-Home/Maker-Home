<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionChangeRequests;

use App\Contracts\Authorizer;
use App\Contracts\People\PersonRepository;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RefusalCode;
use App\Http\Requests\SessionChangeRequests\RequestSessionChangeRequest;
use App\Http\Resources\SessionChangeRequests\SessionChangeRequest;
use App\Models\Sessions\Session;
use App\Services\Permissions\RecordPermissions;
use App\Services\SessionChangeRequests\SessionChangeRequestResources;
use App\Services\SessionChangeRequests\SessionChangeRequests;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Ask for a session one teaches to be moved or canceled (EVT-11): an instructor of the session,
 * while their right over it holds, says what is wanted and why. While nobody is signed up for the session,
 * the move or the cancel is made at once and the answer is the request approved, made automatically.
 * Otherwise the request waits in the events role's list, and one request of a session waits at a time.
 */
final readonly class RequestSessionChange
{
    /**
     * @param  SessionChangeRequests  $requests  Makes the request.
     * @param  SessionChangeRequestResources  $resources  The answer.
     * @param  PersonRepository  $people  Who asks.
     * @param  Authorizer  $permissions  Whether the caller may read every session, for the words of a double booking.
     */
    public function __construct(
        private SessionChangeRequests $requests,
        private SessionChangeRequestResources $resources,
        private PersonRepository $people,
        private Authorizer $permissions,
    ) {}

    /**
     * Ask.
     *
     * @param  RequestSessionChangeRequest  $request  What is asked, and why.
     * @param  Session  $sessionId  The class the path names.
     * @return SessionChangeRequest|Refusal|RefusalResponse A refusal: `noCredential` for a caller who is neither a
     *                                                      person signed in nor a key on record; `permissionMissing`
     *                                                      for a person taken off the class meanwhile;
     *                                                      `changeRequestPending`, carrying the request waiting;
     *                                                      `sessionCanceled`; `sessionEnded`; `invalidArgument` for
     *                                                      a move that changes nothing, times at fault or a reason
     *                                                      left out where one is needed; `unknownReference` for an
     *                                                      area not on record; `areaClash` for a move made at once
     *                                                      into an area held then, naming the other event where the
     *                                                      caller may read it; `overLimit` with `Retry-After` for a
     *                                                      change made at once past the classes the caller
     *                                                      schedules in a day.
     */
    public function __invoke(RequestSessionChangeRequest $request, Session $sessionId): SessionChangeRequest|Refusal|RefusalResponse
    {
        $caller = Caller::of($request);
        $signedIn = $caller->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $made = $this->requests->request($sessionId, $by, $request->ask(), fn (): bool => $this->permissions->checkAllRecords($caller, Permission::EventsSessionView) === true);
        if ($made instanceof Refusal && $made->code === RefusalCode::PermissionMissing && $made->permission === Permission::EventsSessionChangeRequestMineCreate) {
            // A person taken off the class since the permission step: refused at the records, and counted as that step counts it.
            return RecordPermissions::notPermitted($request, Permission::EventsSessionChangeRequestMineCreate);
        }

        return $made instanceof Refusal || $made instanceof RefusalResponse ? $made : $this->resources->of([$made])[0];
    }
}
