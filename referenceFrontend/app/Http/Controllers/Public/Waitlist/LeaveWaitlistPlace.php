<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Waitlist;

use App\ApiClient\Refusal;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\FormOutcome;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * `DELETE /waitlist/{sessionWaitlistEntryId}`: "No thanks" or "Leave the list" on the page a waiting list's
 * link opens (docs/design.md EVT-31, SEC-32, `leaveSessionWaitlist`), behind the kit's "are you sure" box.
 * With the link's token it ends that one place; with a seat offered this declines it, and the server
 * passes the seat on at once. The browser goes back to the place's page, which draws it ended; a press
 * made in place (public/assets/parts.js) is answered with that page, whose place is drawn again. What was
 * done is said, and a refusal goes back there in the server's words. Where the browser holds no token for
 * the place, the page says the link no longer works. It goes with the place's version tag as the link's page
 * read it ({@see RecordTags}).
 */
final readonly class LeaveWaitlistPlace
{
    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  FormOutcome  $outcome  Back to the place's page.
     * @param  ClockInterface  $clock  Now.
     * @param  UrlGenerator  $urls  The place's page.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private FormOutcome $outcome,
        private ClockInterface $clock,
        private UrlGenerator $urls,
    ) {}

    /**
     * Leave.
     *
     * @param  Request  $request  The press.
     * @param  string  $sessionWaitlistEntryId  The place, from the path.
     */
    public function __invoke(Request $request, string $sessionWaitlistEntryId): RedirectResponse
    {
        $place = $this->urls->route('waitlistLinks.show', ['sessionWaitlistEntryId' => $sessionWaitlistEntryId]);
        $token = $this->tokens->tokenFor($sessionWaitlistEntryId, SinglePurposeLinkType::WaitlistEntry->value, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return $this->outcome->shown($request, $place, ShowWaitlistPlace::PART);
        }
        $etag = RecordTags::sent($request);
        if ($etag === null) {
            return $this->outcome->untagged($request, 'leaveSessionWaitlist', ShowWaitlistPlace::FORM, $place);
        }
        $left = $this->links->client($token)->leaveSessionWaitlist($sessionWaitlistEntryId, $etag);

        return $left instanceof Refusal
            ? $this->outcome->refused($request, $left, 'leaveSessionWaitlist', ShowWaitlistPlace::FORM, $place)
            : $this->outcome->shown($request, $place, ShowWaitlistPlace::PART);
    }
}
