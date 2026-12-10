<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Middleware\ResolveInputIds;
use App\Http\Requests\Events\ResetPracticeClassRequest;
use App\Http\Resources\Calendar\CalendarEvent;
use App\Models\Events\Event;
use App\Services\Events\Practice\PracticeAnswerer;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Start over on the practice class (docs/design.md EVT-48, POR-21), called by the teacher card's Start over and
 * Take the tour on the practice class: what was pressed on it is forgotten, and with `forTour` the class is set so
 * that every control the card's guided tour lights is on the card at once. It answers the class as readEvent
 * gives it. Being the class's instructor alone gives it, and no role does. The practice class is answered by the
 * step that answers it, with the practice answerer. A class on record that the caller teaches is no practice
 * class: it is answered `unknownReference` on its id, a reference to nothing this starts over, and nothing of it
 * changes; any other id is answered as an id that names nothing, by the steps that judge the path.
 */
final readonly class ResetPracticeClass
{
    /**
     * @param  PracticeAnswerer  $practice  The one place the practice class is answered.
     */
    public function __construct(private PracticeAnswerer $practice) {}

    /**
     * Start over.
     *
     * @param  ResetPracticeClassRequest  $request  Whether the class is set for the tour.
     * @param  Event  $eventId  The event the path names.
     * @return CalendarEvent|Refusal The practice class as readEvent gives it; a refusal with code `unknownReference` for a class on record, which is no practice class.
     */
    public function __invoke(ResetPracticeClassRequest $request, Event $eventId): CalendarEvent|Refusal
    {
        $answer = $this->practice->answer('resetPracticeClass', ['eventId' => $eventId->public_id], $request->validated(), Caller::of($request));

        return $answer instanceof CalendarEvent ? $answer : ResolveInputIds::unknown('eventId');
    }
}
