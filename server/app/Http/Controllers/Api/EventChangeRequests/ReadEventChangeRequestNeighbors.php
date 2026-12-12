<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\EventChangeRequests;

use App\Http\Resources\Lists\ListNeighbor;
use App\Http\Resources\Lists\ListNeighbors;
use App\Models\EventChangeRequests\EventChangeRequest;
use App\Models\Events\Event;
use App\Services\EventChangeRequests\EventChangeRequestReader;
use App\Services\EventChangeRequests\EventChangeRequestVisibility;
use App\Services\Events\EventRules;
use App\Services\Permissions\RecordPermissions;
use App\Support\Api\Caller;
use App\Support\Refusal;
use Illuminate\Http\Request;

/**
 * Read where a request to move or cancel a class stands in the list of its class's requests (docs/design.md
 * ADM-1, EVT-11): the requests before and after it in the list's own order, the newest first, its place and
 * the total, so that a request's page can step through its class's requests. It stands under the list's own
 * path, beside it, and the list takes no filter, so the read takes no field.
 *
 * It is read as the list is, under its permission, from the one query both call
 * ({@see EventChangeRequestReader::neighbors()}) with the one sight both ask ({@see EventChangeRequestVisibility}):
 * an admin who reads every request steps through every one of the class, and an instructor of the class
 * through those they asked alone, so a request another instructor asked is never a neighbor and never
 * counted. The request the path names is answered or refused exactly as reading it is: one another
 * instructor asked, or one of another class, is refused as an id that names nothing is refused (SEC-10). Each neighbor is named by its
 * class's title, as the list's row gives it, and names no person. The list is worked out afresh and nothing
 * is kept.
 */
final readonly class ReadEventChangeRequestNeighbors
{
    /**
     * @param  EventChangeRequestReader  $reader  The list.
     * @param  EventChangeRequestVisibility  $visibility  Whose requests the caller is given.
     * @param  RecordPermissions  $records  Refuses a request the caller is not given as one that does not exist.
     * @param  EventRules  $rules  The class's title, its course's for a class.
     */
    public function __construct(
        private EventChangeRequestReader $reader,
        private EventChangeRequestVisibility $visibility,
        private RecordPermissions $records,
        private EventRules $rules,
    ) {}

    /**
     * The request's place.
     *
     * @param  Request  $request  The call, which carries nothing.
     * @param  Event  $eventId  The class the path names, whose list it is.
     * @param  EventChangeRequest  $eventChangeRequestId  The request the path names.
     * @return ListNeighbors|Refusal A refusal with code `permissionMissing` for a request the caller neither
     *                               reads among every one nor asked, or one of another class, as for an id of none.
     */
    public function __invoke(Request $request, Event $eventId, EventChangeRequest $eventChangeRequestId): ListNeighbors|Refusal
    {
        $caller = Caller::of($request);
        if ($eventChangeRequestId->event_id !== $eventId->id || ! $this->visibility->sees($caller, $eventChangeRequestId)) {
            return $this->records->asMissing($request, 'eventChangeRequestId');
        }
        $title = $this->rules->of([$eventId])[$eventId->id]->title ?? '';
        $neighbors = $this->reader->neighbors($eventChangeRequestId, $this->visibility->askedBy($caller));

        return ListNeighbors::of($neighbors->map(static fn (EventChangeRequest $neighbor): ListNeighbor => new ListNeighbor($neighbor->publicId(), $title)));
    }
}
