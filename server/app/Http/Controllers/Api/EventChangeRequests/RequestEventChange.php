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
 * while their right over it holds, says what is wanted and why. While nobody is signed up for the class,
 * the move or the cancel is made at once and the answer is the request approved, made automatically.
 * Otherwise the request waits in the events role's queue, and one request of a class waits at a time.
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
     *                                    changes nothing, meetings at fault or a reason left out where
     *                                    one is needed; `unknownReference` for an area or a meeting not on
     *                                    record; `areaClash` for a move made at once into an area held then.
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
