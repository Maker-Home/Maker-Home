<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Sessions;

use App\Http\Middleware\ResolveInputIds;
use App\Http\Requests\Sessions\ResetPracticeSessionRequest;
use App\Http\Resources\Calendar\Session as SessionResource;
use App\Models\Sessions\Session;
use App\Services\Sessions\Practice\PracticeAnswerer;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Start over on the practice session (docs/design.md EVT-48, POR-21), called by the teacher card's Start over and
 * Take the tour on the practice session: what was pressed on it is forgotten, and with `forTour` the session is set so
 * that every control the card's guided tour lights is on the card at once. It answers the session as readSession
 * gives it. Being the session's instructor alone gives it, and no role does. The practice session is answered by the
 * step that answers it, with the practice answerer. A session on record that the caller teaches is no practice
 * session: it is answered `unknownReference` on its id, a reference to nothing this starts over, and nothing of it
 * changes; any other id is answered as an id that names nothing, by the steps that judge the path.
 */
final readonly class ResetPracticeSession
{
    /**
     * @param  PracticeAnswerer  $practice  The one place the practice session is answered.
     */
    public function __construct(private PracticeAnswerer $practice) {}

    /**
     * Start over.
     *
     * @param  ResetPracticeSessionRequest  $request  Whether the class is set for the tour.
     * @param  Session  $sessionId  The session the path names.
     * @return SessionResource|Refusal The practice session as readSession gives it; a refusal with code `unknownReference` for a class on record, which is no practice session.
     */
    public function __invoke(ResetPracticeSessionRequest $request, Session $sessionId): SessionResource|Refusal
    {
        $answer = $this->practice->answer('resetPracticeSession', ['sessionId' => $sessionId->public_id], $request->validated(), Caller::of($request));

        return $answer instanceof SessionResource ? $answer : ResolveInputIds::unknown('sessionId');
    }
}
