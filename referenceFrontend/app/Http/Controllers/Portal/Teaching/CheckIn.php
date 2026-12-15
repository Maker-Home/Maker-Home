<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Events\RosterActions;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/teaching/{eventId}/registrations/{eventRegistrationId}/checkIn`: Check in, on a
 * class's roster (docs/design.md POR-12, EVT-9, AGR-6): checks the person in, with the form's
 * idempotency key, and goes back to the roster.
 */
final readonly class CheckIn
{
    /**
     * @param  RosterActions  $actions  The roster's marks.
     * @param  UrlGenerator  $urls  The roster's address.
     */
    public function __construct(
        private RosterActions $actions,
        private UrlGenerator $urls,
    ) {}

    /**
     * The press.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The class.
     * @param  string  $eventRegistrationId  The registration.
     */
    public function __invoke(Request $request, string $eventId, string $eventRegistrationId): RedirectResponse
    {
        return $this->actions->checkIn($request, $eventId, $eventRegistrationId, $this->card($eventId));
    }

    /**
     * The roster.
     *
     * @param  string  $eventId  The class.
     */
    private function card(string $eventId): string
    {
        return $this->urls->route('portal.teaching.class', ['eventId' => $eventId]);
    }
}
