<?php

declare(strict_types=1);

namespace App\Http\Controllers\Api\Registrations;

use App\Http\Requests\PagedListRequest;
use App\Http\Resources\Registrations\RegistrantList;
use App\Models\Events\Event;
use App\Services\Registrations\RegistrationAnswers;
use App\Services\Registrations\RegistrationReader;
use App\Support\Refusal;
use App\Support\Registrations\RegistrationFilter;

/**
 * List who is registered for an event, for admins (docs/design.md ADM-1, EVT-12): each person's name, where
 * their registration stands and whether they are current in the waiver the event asks, the first registered
 * first, canceled ones included. A person the caller may not see is left out (R129).
 */
final readonly class ListEventRegistrations
{
    /**
     * @param  RegistrationReader  $reader  The registrations.
     * @param  RegistrationAnswers  $answers  The answer for each.
     */
    public function __construct(
        private RegistrationReader $reader,
        private RegistrationAnswers $answers,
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

        return new RegistrantList($this->answers->registrants($eventId, $page->items), $page->nextCursor);
    }
}
