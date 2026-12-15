<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionRequests;

use App\Http\Requests\SessionRequests\WithdrawSessionRequestRequest;
use App\Http\Resources\SessionRequests\SessionRequest;
use App\Models\SessionRequests\SessionRequest as SessionRequestRecord;
use App\Services\IntegrationKeys\ActedByCaller;
use App\Services\IntegrationKeys\KeyColumns;
use App\Services\SessionRequests\SessionRequestResources;
use App\Services\SessionRequests\SessionRequests;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Withdraw a session request (docs/design.md EVT-17): its person withdraws it from the portal's list of
 * requests, and it ends as withdrawn; an admin who runs events closes it from the admins' list with a
 * reason, and its person is told why. One ended already is answered as it stands.
 *
 * An integration key given the permission closes any request as an admin does, with a reason its person is
 * told, and the request records the key as who ended it (API-22). Until the migration that keeps the key
 * has run, a key is refused as unavailable.
 */
final readonly class WithdrawSessionRequest
{
    /**
     * @param  SessionRequests  $requests  Withdraws it.
     * @param  SessionRequestResources  $resources  The answer.
     * @param  ActedByCaller  $actors  Who withdraws it: the person signed in, or an integration key.
     * @param  KeyColumns  $keyColumns  Whether the request keeps the key yet.
     */
    public function __construct(
        private SessionRequests $requests,
        private SessionRequestResources $resources,
        private ActedByCaller $actors,
        private KeyColumns $keyColumns,
    ) {}

    /**
     * Withdraw it.
     *
     * @param  WithdrawSessionRequestRequest  $request  An admin's reason.
     * @param  SessionRequestRecord  $sessionRequestId  The request the path names.
     * @return SessionRequest|Refusal A refusal with code `invalidArgument` for an admin or a key that gives no
     *                                reason, or a person who gives one for their own request; `unavailable`
     *                                for a key while the update that keeps it has not run.
     */
    public function __invoke(WithdrawSessionRequestRequest $request, SessionRequestRecord $sessionRequestId): SessionRequest|Refusal
    {
        $by = $this->actors->signedIn(Caller::of($request));
        if ($by === null) {
            return StandardRefusals::noCredential();
        }
        $pending = $this->keyColumns->refusal($by, 'close session requests', ['session_requests.ended_by_integration_key_id']);
        if ($pending !== null) {
            return $pending;
        }
        $withdrawn = $this->requests->withdraw($sessionRequestId, $by, $request->reason());

        return $withdrawn instanceof Refusal ? $withdrawn : $this->resources->of([$withdrawn])[0];
    }
}
