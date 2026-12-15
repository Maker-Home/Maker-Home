<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionRequests;

use App\Enums\Catalogue\Permission;
use App\Http\Requests\SessionRequests\ChangeSessionRequestRequest;
use App\Http\Resources\SessionRequests\SessionRequest;
use App\Models\SessionRequests\SessionRequest as SessionRequestRecord;
use App\Services\SessionRequests\SessionRequestAuthorization;
use App\Services\SessionRequests\SessionRequestResources;
use App\Services\SessionRequests\SessionRequests;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Change a session request (docs/design.md EVT-17): its person, or an admin who runs events, changes the
 * days and times that suit, from the portal's list of requests or the admins' list. An admin who runs
 * events also puts a suggestion under a program, after which it counts as an ask for that program, and changes
 * or clears the area it names; a steward of the suggestion's area does the same, naming only an area of
 * their own (PRM-5).
 */
final readonly class ChangeSessionRequest
{
    /**
     * @param  SessionRequests  $requests  Changes it.
     * @param  SessionRequestResources  $resources  The answer.
     * @param  SessionRequestAuthorization  $authorization  Whether the caller manages the request, and the areas they may name.
     */
    public function __construct(
        private SessionRequests $requests,
        private SessionRequestResources $resources,
        private SessionRequestAuthorization $authorization,
    ) {}

    /**
     * Change it.
     *
     * @param  ChangeSessionRequestRequest  $request  What changes.
     * @param  SessionRequestRecord  $sessionRequestId  The request the path names.
     * @return SessionRequest|Refusal A refusal: `invalidArgument` for a program or an area sent for a request that is no
     *                                suggestion; `permissionMissing` for a program or an area sent by its person;
     *                                `unknownReference` for a program not offered or an area the caller may not
     *                                name; `sessionScheduled` while a class of the program is coming;
     *                                `alreadyRequested` where the person has an open request for the program.
     */
    public function __invoke(ChangeSessionRequestRequest $request, SessionRequestRecord $sessionRequestId): SessionRequest|Refusal
    {
        $caller = Caller::of($request);
        $byRole = $this->authorization->isAuthorized($caller, Permission::EventsSessionRequestEdit, $sessionRequestId);
        $changed = $this->requests->change($sessionRequestId, $request->change(), $byRole, $this->authorization->areaKeys($caller, Permission::EventsSessionRequestEdit));

        return $changed instanceof Refusal ? $changed : $this->resources->of([$changed])[0];
    }
}
