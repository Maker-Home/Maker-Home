<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Support\Addresses\Addresses;
use App\Support\Admin\RecordTags;
use App\Support\Admin\RefererPage;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /sessions/{sessionId}/waitlist-entries/{sessionWaitlistEntryId}`: the person signed in leaves an
 * session's waiting list (docs/design.md EVT-31, `leaveSessionWaitlist`), from the session's panel or from their
 * page of registrations, behind an "are you sure" box. With a seat offered this declines it, and the
 * server passes it on at once. The browser goes back to the page the press was made on: the page of
 * registrations where the request's Referer from this frontend names it, and otherwise the session's page,
 * which then offers to join again. So a press made in place (public/assets/parts.js) is answered with the
 * page it was made on. What was done is said ("You left the waiting list."), and a refusal is drawn on the
 * panel, or at the top of the part "Waiting lists", in the server's words. It goes with the place's version
 * tag as the page drew it ({@see RecordTags}).
 */
final readonly class LeaveSessionWaitlist
{
    /**
     * @param  ApiClient  $api  The API, with the person's token.
     * @param  FormOutcome  $outcome  Back to the page the press was made on.
     * @param  UrlGenerator  $urls  The session's page and the page of registrations.
     * @param  Addresses  $addresses  The pages of a program and of a session.
     */
    public function __construct(
        private ApiClient $api,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private Addresses $addresses,
    ) {}

    /**
     * Leave.
     *
     * @param  Request  $request  The form.
     * @param  string  $sessionId  The session's id, from the path, whose page the browser goes back to.
     * @param  string  $sessionWaitlistEntryId  The place's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId, string $sessionWaitlistEntryId): RedirectResponse
    {
        $backTo = $this->backTo($request, $sessionId);
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'leaveSessionWaitlist', MemberSide::WAITLIST_FORM, $backTo);
        }
        $left = $this->api->leaveSessionWaitlist($sessionWaitlistEntryId, $etag);

        return $left instanceof Refusal
            ? $this->outcome->refused($request, $left, 'leaveSessionWaitlist', MemberSide::WAITLIST_FORM, $backTo)
            : $this->outcome->done($request, $backTo, WaitlistWords::LEFT);
    }

    /**
     * The page the press was made on: the page of registrations where the Referer is that page of this
     * frontend ({@see RefererPage}), and otherwise the session's page.
     *
     * @param  Request  $request  The press.
     * @param  string  $sessionId  The session's id.
     */
    private function backTo(Request $request, string $sessionId): string
    {
        $registrations = $this->urls->route('portal.registrations');

        return RefererPage::at($request, $registrations) !== null
            ? $registrations
            : $this->addresses->sessionById($sessionId);
    }
}
