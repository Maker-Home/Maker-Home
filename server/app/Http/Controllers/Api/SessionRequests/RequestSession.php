<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionRequests;

use App\Http\Requests\SessionRequests\RequestSessionRequest;
use App\Http\Resources\SessionRequests\SessionRequest;
use App\Models\People\Person;
use App\Services\SessionRequests\SessionRequestResources;
use App\Services\SessionRequests\SessionRequests;
use App\Services\Sessions\ProgramAudiences;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Ask for a session (docs/design.md EVT-17): a person signed in asks for a program to be scheduled, or
 * suggests a program that does not exist yet, with the days and times that suit them, from the page of a
 * program or the portal's page of sessions. They are told first when a session of the program is published.
 * Asking is refused while a session of the program is coming, since the person registers for it or joins its
 * waitlist instead. A suggestion goes to the admins who run events.
 */
final readonly class RequestSession
{
    /**
     * @param  SessionRequests  $requests  Makes the request.
     * @param  SessionRequestResources  $resources  The answer.
     * @param  ProgramAudiences  $audiences  Whether the caller is a member now.
     */
    public function __construct(
        private SessionRequests $requests,
        private SessionRequestResources $resources,
        private ProgramAudiences $audiences,
    ) {}

    /**
     * Ask.
     *
     * @param  RequestSessionRequest  $request  The program or the suggestion, and the days and times.
     * @param  Person  $personId  The person the path names, who asks for themselves.
     * @return SessionRequest|Refusal A refusal: `audienceExcludes` for a person who is not a member where only
     *                                members may ask, or the program is for members; `unknownReference` for
     *                                a program not offered; `sessionScheduled` while a class of the program is
     *                                coming; `alreadyRequested` for a second open request for one program;
     *                                `overLimit` past the open suggestions one person may have.
     */
    public function __invoke(RequestSessionRequest $request, Person $personId): SessionRequest|Refusal
    {
        $made = $this->requests->request($personId, $request->ask(), $this->audiences->viewerOf(Caller::of($request))->excluded);

        return $made instanceof Refusal ? $made : $this->resources->of([$made])[0];
    }
}
