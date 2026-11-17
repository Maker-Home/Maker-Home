<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Events;

use App\Http\Requests\Events\SetEventAccessRequest;
use App\Http\Resources\Events\ManagedEvent;
use App\Models\Events\Event;
use App\Services\EventGround\EventAccessPlaces;
use App\Services\Events\EventAnswers;
use App\Services\Events\EventAudiences;
use App\Services\Events\EventBook;
use App\Support\Api\Caller;
use App\Support\Refusal;

/**
 * Set what a registration for an event lets its holder into (docs/design.md EVT-34, D122, D285), called by
 * the event's Access edit page when an admin saves it: the areas whose readers it opens and the tools, each
 * waiting for an instructor or not, up to 25 of each, the window from so long before each meeting starts to
 * so long after it ends, and whether an outside door waits for an instructor. It is sent whole and replaces
 * what the event had, which it took from its course or the event it was started from when it was made. Each
 * area and tool is one the caller may see; another is refused as one that does not exist. Each change is in
 * the audit trail. It changes who may come in, so it is an operation of its own. It stores what was set and
 * decides nothing: whether a reader lets a person in is the access decision's.
 */
final readonly class SetEventAccess
{
    /**
     * @param  EventAccessPlaces  $places  Finds each place and asks whether the caller reaches it.
     * @param  EventBook  $book  The events.
     * @param  EventAnswers  $answers  The answer.
     * @param  EventAudiences  $audiences  Which price the caller would pay.
     */
    public function __construct(
        private EventAccessPlaces $places,
        private EventBook $book,
        private EventAnswers $answers,
        private EventAudiences $audiences,
    ) {}

    /**
     * Set it.
     *
     * @param  SetEventAccessRequest  $request  What its registrations open, whole.
     * @param  Event  $eventId  The event the path names.
     * @return ManagedEvent|Refusal A refusal: `unknownReference` naming the field of an area or a tool not
     *                              on record, retired, or not the caller's to see; `eventCanceled`.
     */
    public function __invoke(SetEventAccessRequest $request, Event $eventId): ManagedEvent|Refusal
    {
        $caller = Caller::of($request);
        $access = $this->places->resolve($caller, $request->access(), '');
        if ($access instanceof Refusal) {
            return $access;
        }
        $event = $this->book->setAccess($eventId, $access);

        return $event instanceof Refusal ? $event : $this->answers->managed([$event], $this->audiences->viewerOf($caller))[0];
    }
}
