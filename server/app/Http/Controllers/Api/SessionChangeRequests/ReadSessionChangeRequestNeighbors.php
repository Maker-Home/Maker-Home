<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\SessionChangeRequests;

use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\SessionChangeRequests\SessionChangeRequest;
use App\Models\Sessions\Session;
use App\Services\Permissions\RecordPermissions;
use App\Services\SessionChangeRequests\SessionChangeRequestReader;
use App\Services\SessionChangeRequests\SessionChangeRequestVisibility;
use App\Services\Sessions\SessionRules;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read where a request to move or cancel a session stands in the list of its session's requests (docs/design.md
 * ADM-1, EVT-11): the requests before and after it in the list's own order, the newest first, its place and
 * the total, so that a request's page can step through its session's requests. It stands under the list's own
 * path, beside it, and the list takes no filter, so the read takes no field.
 *
 * It is read as the list is, under its permission, from the one query both call
 * ({@see SessionChangeRequestReader::neighbors()}) with the one sight both ask ({@see SessionChangeRequestVisibility}):
 * an admin who reads every request steps through every one of the session, and an instructor of the session
 * through those they asked alone, so a request another instructor asked is never a neighbor and never
 * counted. The request the path names is answered or refused exactly as reading it is: one another
 * instructor asked, or one of another session, is refused as an id that names nothing is refused (SEC-10). Each neighbor is named by its
 * session's title, as the list's row gives it, and names no person. The list is worked out afresh and nothing
 * is kept.
 */
final readonly class ReadSessionChangeRequestNeighbors
{
    /**
     * @param  SessionChangeRequestReader  $reader  The list.
     * @param  SessionChangeRequestVisibility  $visibility  Whose requests the caller is given.
     * @param  RecordPermissions  $records  Refuses a request the caller is not given as one that does not exist.
     * @param  SessionRules  $rules  The session's title, its program's for a session.
     */
    public function __construct(
        private SessionChangeRequestReader $reader,
        private SessionChangeRequestVisibility $visibility,
        private RecordPermissions $records,
        private SessionRules $rules,
    ) {}

    /**
     * The request's place.
     *
     * @param  Request  $request  The call, which carries nothing.
     * @param  Session  $sessionId  The class the path names, whose list it is.
     * @param  SessionChangeRequest  $sessionChangeRequestId  The request the path names.
     * @return ListNeighbors|Refusal A refusal with code `permissionMissing` for a request the caller neither
     *                               reads among every one nor asked, or one of another class, as for an id of none.
     */
    public function __invoke(Request $request, Session $sessionId, SessionChangeRequest $sessionChangeRequestId): ListNeighbors|Refusal
    {
        $caller = Caller::of($request);
        if ($sessionChangeRequestId->session_id !== $sessionId->id || ! $this->visibility->sees($caller, $sessionChangeRequestId)) {
            return $this->records->asMissing($request, 'sessionChangeRequestId');
        }
        $title = $this->rules->of([$sessionId])[$sessionId->id]->title ?? '';
        $neighbors = $this->reader->neighbors($sessionChangeRequestId, $this->visibility->askedBy($caller));

        return ListNeighbors::of($neighbors->map(static fn (SessionChangeRequest $neighbor): ListNeighbor => new ListNeighbor($neighbor->publicId(), $title)));
    }
}
