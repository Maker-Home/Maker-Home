<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\Http\Controllers\Portal\Registrations\Cancellations;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /events/{eventId}/registrations/{eventRegistrationId}/cancellation`: the person signed in cancels
 * their registration from the event's panel (docs/design.md EVT-7), and the panel then says it is
 * canceled and what is given back, or draws the server's refusal ({@see Cancellations}).
 */
final readonly class CancelFromPanel
{
    /**
     * @param  Cancellations  $cancellations  Cancels.
     * @param  UrlGenerator  $urls  The event's page.
     */
    public function __construct(
        private Cancellations $cancellations,
        private UrlGenerator $urls,
    ) {}

    /**
     * Cancel.
     *
     * @param  Request  $request  The form, with its idempotency key.
     * @param  string  $eventId  The event's id, from the path, whose page the browser goes back to.
     * @param  string  $eventRegistrationId  The registration's id, from the path.
     */
    public function __invoke(Request $request, string $eventId, string $eventRegistrationId): RedirectResponse
    {
        return $this->cancellations->cancel($request, $eventRegistrationId, MemberSide::CANCEL_FORM, $this->urls->route('events.event', ['eventId' => $eventId]));
    }
}
