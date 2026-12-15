<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\JoinSessionWaitlistRequest;
use App\ApiClient\Omitted;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Services\Admin\FormOutcome;
use App\Services\SignIn\SignedInSession;
use App\Support\Admin\FormInput;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /sessions/{sessionId}/waitlistEntries`: "Join the waiting list" on a full session's panel (docs/design.md
 * EVT-6, EVT-31, `joinSessionWaitlist`). Nothing is paid to join. At a session that waits by pricing level the
 * press names the sold-out level whose list it joins, which is sent as its `pricingLevelId`. A person signed in joins as themselves
 * and sends nothing more; the panel then reads their place from the server. A visitor joins with the
 * email address the place's messages go to, typed twice as registering asks it, which is checked here and
 * sent once, at a full session or under the form that registers where a level is sold out; the server gives
 * a visitor no place in line, so the side says once that they are on it. Either
 * way what was done is said ("You are on the waiting list."), as a notice where the press acts in place
 * (public/assets/parts.js). The form carries its idempotency key, so a second press joins once, and every
 * answer goes back to the session's page, a refusal drawn on the side in the server's words.
 */
final readonly class JoinSessionWaitlist
{
    /**
     * @param  ApiClient  $api  The API, with the person's token where one is signed in.
     * @param  SignedInSession  $session  Whether a person is signed in here.
     * @param  FormOutcome  $outcome  Back to the session's page.
     * @param  UrlGenerator  $urls  The session's page.
     */
    public function __construct(
        private ApiClient $api,
        private SignedInSession $session,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Join.
     *
     * @param  Request  $request  The form: its idempotency key, and for a visitor the email address twice.
     * @param  string  $sessionId  The session's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId): RedirectResponse
    {
        $backTo = $this->urls->route('sessions.show', ['sessionId' => $sessionId]);
        $key = FormInput::text($request, IdempotencyKeys::FIELD);
        $level = FormInput::text($request, WaitlistWords::LEVEL_FIELD);
        $level = $level === '' ? Omitted::Field : $level;
        if ($this->session->isSignedIn()) {
            $joined = $this->api->joinSessionWaitlist($sessionId, new JoinSessionWaitlistRequest(pricingLevelId: $level), $key);

            return $joined instanceof Refusal
                ? $this->outcome->refused($request, $joined, 'joinSessionWaitlist', MemberSide::WAITLIST_FORM, $backTo)
                : $this->outcome->done($request, $backTo, WaitlistWords::JOINED);
        }
        $email = trim(FormInput::text($request, 'email'));
        if (StartSessionPurchase::comparable($email) !== StartSessionPurchase::comparable(FormInput::text($request, StartSessionPurchase::CONFIRM_EMAIL_FIELD))) {
            return $this->outcome->refused($request, new Refusal(new RefusalError(RefusalCode::InvalidArgument->value, StartSessionPurchase::EMAILS_DIFFER, 'The email address and its confirmation differ.', [StartSessionPurchase::CONFIRM_EMAIL_FIELD => StartSessionPurchase::EMAILS_DIFFER], null, null, null, null, null, null, null, null, null, null, null, null)), 'joinSessionWaitlist', NonmemberSide::WAITLIST_FORM, $backTo);
        }
        $joined = $this->api->joinSessionWaitlist($sessionId, new JoinSessionWaitlistRequest(pricingLevelId: $level, email: $email), $key);
        if ($joined instanceof Refusal) {
            return $this->outcome->refused($request, $joined, 'joinSessionWaitlist', NonmemberSide::WAITLIST_FORM, $backTo);
        }

        return $this->outcome->done($request, $backTo, WaitlistWords::JOINED);
    }
}
