<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Registrations\RegistrantList;
use App\Models\Events\Event;
use App\Services\Registrations\RegistrationAnswers;
use App\Services\Registrations\RegistrationReader;
use App\Services\Registrations\RosterReach;
use App\Support\Api\Caller;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationFilter;

/**
 * List who is registered for an event, the roster (docs/design.md ADM-1, EVT-9, EVT-10, EVT-12): each
 * person's name, where their registration stands and whether they are current in the waiver the event
 * asks, whether they attended, their no-show marks and their mark of completion, the first registered
 * first, canceled ones included. An admin is given the people they may see (R129); an instructor of the
 * class every person, and only what taking attendance needs.
 */
final readonly class ListEventRegistrations
{
    /**
     * @param  RegistrationReader  $reader  The registrations.
     * @param  RegistrationAnswers  $answers  The answer for each.
     * @param  RosterReach  $reach  Whom the caller is given, and how much of each.
     */
    public function __construct(
        private RegistrationReader $reader,
        private RegistrationAnswers $answers,
        private RosterReach $reach,
    ) {}

    /**
     * One page of who is registered.
     *
     * @param  PagedListRequest  $request  The page.
     * @param  Event  $eventId  The event the path named.
     * @return RegistrantList|Refusal A refusal with code `malformed` for a cursor this list did not give.
     */
    public function __invoke(PagedListRequest $request, Event $eventId): RegistrantList|Refusal
    {
        $page = $this->reader->page(new RegistrationFilter(eventKey: $eventId->id), $request->page());
        if ($page instanceof Refusal) {
            return $page;
        }

        $caller = Caller::of($request);

        return new RegistrantList($this->answers->registrants($eventId, $this->reach->given($caller, $page->items), $this->reach->whole($caller)), $page->nextCursor);
    }
}
