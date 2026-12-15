<?php

declare(strict_types=1);

namespace App\Http\Controllers\Portal\Teaching;

use App\Services\Events\RosterActions;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /portal/teaching/{eventId}/registrations/{eventRegistrationId}/didNotComplete`:
 * Did not complete, with its note, on a class's roster (docs/design.md POR-12, EVT-10), sent from its form
 * ({@see ShowMarkNotCompleted}), a refusal going back to that form. Back to the roster.
 */
final readonly class MarkNotCompleted
{
    /**
     * @param  RosterActions  $actions  The roster's marks.
     * @param  UrlGenerator  $urls  The roster's address and the form's.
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
        $at = ['eventId' => $eventId, 'eventRegistrationId' => $eventRegistrationId];

        return $this->actions->notComplete($request, $eventRegistrationId, $this->urls->route('portal.teaching.class', ['eventId' => $eventId]), $this->urls->route('portal.teaching.notCompleted.show', $at));
    }
}
