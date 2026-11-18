<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /events/{eventId}/waitlistEntries/{eventWaitlistEntryId}`: the person signed in leaves an
 * event's waiting list (docs/design.md EVT-31, `leaveEventWaitlist`), from the event's panel or from their
 * page of registrations, behind an "are you sure" box. With a seat offered this declines it, and the
 * server passes it on at once. The browser goes back to the event's page, which then offers to join again;
 * a refusal is drawn on the panel in the server's words.
 */
final readonly class LeaveEventWaitlist
{
    /**
     * @param  ApiClient  $api  The API, with the person's token.
     * @param  FormOutcome  $outcome  Back to the event's page.
     * @param  UrlGenerator  $urls  The event's page.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Leave.
     *
     * @param  Request  $request  The form.
     * @param  string  $eventId  The event's id, from the path, whose page the browser goes back to.
     * @param  string  $eventWaitlistEntryId  The place's id, from the path.
     */
    public function __invoke(Request $request, string $eventId, string $eventWaitlistEntryId): RedirectResponse
    {
        $backTo = $this->urls->route('events.event', ['eventId' => $eventId]);
        $left = $this->api->leaveEventWaitlist($eventWaitlistEntryId);

        return $left instanceof Refusal
            ? $this->outcome->refused($request, $left, 'leaveEventWaitlist', MemberSide::WAITLIST_FORM, $backTo)
            : new RedirectResponse($backTo, 303);
    }
}
