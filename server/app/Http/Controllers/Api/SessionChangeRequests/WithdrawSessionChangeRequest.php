<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionChangeRequests;

use App\Contracts\People\PersonRepository;
use App\Http\Resources\SessionChangeRequests\SessionChangeRequest as SessionChangeRequestResource;
use App\Models\SessionChangeRequests\SessionChangeRequest;
use App\Services\Permissions\RecordPermissions;
use App\Services\SessionChangeRequests\SessionChangeRequestResources;
use App\Services\SessionChangeRequests\SessionChangeRequests;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Withdraw a request to move or cancel a session (docs/design.md EVT-11): the instructor who asked takes it
 * back while it waits, and it leaves the events role's list. A request another instructor of the session
 * asked is refused exactly as one that is not there is refused them (SEC-10). The answer is the request as its read gives it, withdrawn, with
 * its new tag.
 */
final readonly class WithdrawSessionChangeRequest
{
    /**
     * @param  SessionChangeRequests  $requests  Withdraws it.
     * @param  PersonRepository  $people  Who withdraws it.
     * @param  SessionChangeRequestResources  $resources  The answer.
     * @param  RecordPermissions  $records  Refuses a request another person asked as one that does not exist.
     */
    public function __construct(
        private SessionChangeRequests $requests,
        private PersonRepository $people,
        private SessionChangeRequestResources $resources,
        private RecordPermissions $records,
    ) {}

    /**
     * Withdraw it.
     *
     * @param  Request  $request  The call, which carries nothing.
     * @param  SessionChangeRequest  $sessionChangeRequestId  The request the path names.
     * @return SessionChangeRequestResource|Refusal The request, withdrawn; a refusal with code `noCredential` for a caller who is neither a person signed in nor a key on record;
     *                                              `permissionMissing`
     *                                              for a request another person asked, as for an id of none;
     *                                              `changeRequestDecided` for one no longer waiting.
     */
    public function __invoke(Request $request, SessionChangeRequest $sessionChangeRequestId): SessionChangeRequestResource|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        if ($sessionChangeRequestId->requested_by_person_id !== $by->id) {
            return $this->records->asMissing($request, 'sessionChangeRequestId');
        }
        $withdrawn = $this->requests->withdraw($sessionChangeRequestId, $by);

        return $withdrawn instanceof Refusal ? $withdrawn : $this->resources->of([$withdrawn])[0];
    }
}
