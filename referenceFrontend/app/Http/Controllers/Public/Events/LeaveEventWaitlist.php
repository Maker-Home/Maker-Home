<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RefererPage;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /events/{eventId}/waitlistEntries/{eventWaitlistEntryId}`: the person signed in leaves an
 * event's waiting list (docs/design.md EVT-31, `leaveEventWaitlist`), from the event's panel or from their
 * page of registrations, behind an "are you sure" box. With a seat offered this declines it, and the
 * server passes it on at once. The browser goes back to the page the press was made on: the page of
 * registrations where the request's Referer from this frontend names it, and otherwise the event's page,
 * which then offers to join again. So a press made in place (public/assets/parts.js) is answered with the
 * page it was made on. What was done is said ("You left the waiting list."), and a refusal is drawn on the
 * panel, or at the top of the part "Waiting lists", in the server's words. It goes with the place's version
 * tag as the page drew it ({@see RecordTags}).
 */
final readonly class LeaveEventWaitlist
{
    /**
     * @param  ApiClient  $api  The API, with the person's token.
     * @param  FormOutcome  $outcome  Back to the page the press was made on.
     * @param  UrlGenerator  $urls  The event's page and the page of registrations.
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
        $backTo = $this->backTo($request, $eventId);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'leaveEventWaitlist', MemberSide::WAITLIST_FORM, $backTo);
        }
        $left = $this->api->leaveEventWaitlist($eventWaitlistEntryId, $etag);

        return $left instanceof Refusal
            ? $this->outcome->refused($request, $left, 'leaveEventWaitlist', MemberSide::WAITLIST_FORM, $backTo)
            : $this->outcome->done($request, $backTo, WaitlistWords::LEFT);
    }

    /**
     * The page the press was made on: the page of registrations where the Referer is that page of this
     * frontend ({@see RefererPage}), and otherwise the event's page.
     *
     * @param  Request  $request  The press.
     * @param  string  $eventId  The event's id.
     */
    private function backTo(Request $request, string $eventId): string
    {
        $registrations = $this->urls->route('portal.registrations');

        return RefererPage::at($request, $registrations) !== null
            ? $registrations
            : $this->urls->route('events.event', ['eventId' => $eventId]);
    }
}
