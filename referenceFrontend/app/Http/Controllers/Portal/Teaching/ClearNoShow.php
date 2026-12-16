<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Sessions\RosterActions;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /portal/teaching/{sessionId}/registrations/{registrationId}/no-show`: Undo a
 * no-show, on a class's roster (docs/design.md POR-12, EVT-9), and go back to the roster. A refusal of a press on the person's sheet goes back to the sheet ({@see ShowRosterPerson}).
 */
final readonly class ClearNoShow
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
        return $this->actions->clearNoShow($request, $registrationId, $this->card($sessionId), $this->urls->route('portal.teaching.person', ['sessionId' => $sessionId, 'registrationId' => $registrationId]));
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
