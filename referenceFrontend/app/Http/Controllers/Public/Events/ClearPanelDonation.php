<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /events/{eventId}/donation`: "No donation" on the member's side of an event's panel
 * (docs/design.md PAY-18): the donation kept for the event is forgotten ({@see PanelChoices}), and the side
 * is drawn again from a fresh quote without it, for the people the form carries back, with the code kept.
 * It asks the server nothing. It acts in place ({@see ShowEvent::YOURS}).
 */
final readonly class ClearPanelDonation
{
    /**
     * @param  PanelChoices  $choices  The donation kept for the event.
     * @param  UrlGenerator  $urls  The event's page.
     */
    public function __construct(
        private PanelChoices $choices,
        private UrlGenerator $urls,
    ) {}

    /**
     * Take the donation off.
     *
     * @param  Request  $request  The form, with who was ticked.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $this->choices->forgetDonation($eventId);
        $request->flashOnly(['who']);

        return new RedirectResponse($this->urls->route('events.event', ['eventId' => $eventId]), 303);
    }
}
