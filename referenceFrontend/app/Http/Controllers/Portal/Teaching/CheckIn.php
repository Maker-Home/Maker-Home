<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Sessions\RosterActions;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /portal/teaching/{sessionId}/registrations/{registrationId}/check-in`: Check in, on a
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
     * @param  string  $sessionId  The class.
     * @param  string  $registrationId  The registration.
     */
    public function __invoke(Request $request, string $sessionId, string $registrationId): RedirectResponse
    {
        return $this->actions->checkIn($request, $sessionId, $registrationId, $this->card($sessionId), $this->urls->route('portal.teaching.person', ['sessionId' => $sessionId, 'registrationId' => $registrationId]));
    }

    /**
     * The roster.
     *
     * @param  string  $sessionId  The class.
     */
    private function card(string $sessionId): string
    {
        return $this->urls->route('portal.teaching.session', ['sessionId' => $sessionId]);
    }
}
