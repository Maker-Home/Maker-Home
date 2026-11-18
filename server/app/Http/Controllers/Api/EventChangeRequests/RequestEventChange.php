<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventChangeRequests;

use App\Contracts\People\PersonRecords;
use App\Http\Requests\EventChangeRequests\RequestEventChangeRequest;
use App\Http\Resources\EventChangeRequests\EventChangeRequest;
use App\Models\Events\Event;
use App\Services\EventChangeRequests\EventChangeRequestAnswers;
use App\Services\EventChangeRequests\EventChangeRequests;
use App\Support\Api\Caller;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;

/**
 * Ask for a class one teaches to be moved or canceled (docs/design.md EVT-11): an instructor of the class,
 * while their right over it holds, says what is wanted and why, and the request waits in the events role's
 * queue. One request of a class waits at a time.
 */
final readonly class RequestEventChange
{
    /**
     * @param  EventChangeRequests  $requests  Makes the request.
     * @param  EventChangeRequestAnswers  $answers  The answer.
     * @param  PersonRecords  $people  Who asks.
     */
    public function __construct(
        private EventChangeRequests $requests,
        private EventChangeRequestAnswers $answers,
        private PersonRecords $people,
    ) {}

    /**
     * Ask.
     *
     * @param  RequestEventChangeRequest  $request  What is asked, and why.
     * @param  Event  $eventId  The class the path names.
     * @return EventChangeRequest|Refusal A refusal: `changeRequestPending`, carrying the request waiting;
     *                                    `eventCanceled`; `eventEnded`; `malformed` for a move that
     *                                    changes nothing or meetings at fault; `unknownReference` for an
     *                                    area or a meeting not on record.
     */
    public function __invoke(RequestEventChangeRequest $request, Event $eventId): EventChangeRequest|Refusal
    {
        $signedIn = Caller::of($request)->signedInPersonId();
        $by = $signedIn === null ? null : $this->people->find($signedIn->value);
        if ($by === null) {
            return StandardRefusals::notFound();
        }
        $made = $this->requests->request($eventId, $by, $request->ask());

        return $made instanceof Refusal ? $made : $this->answers->of([$made])[0];
    }
}
