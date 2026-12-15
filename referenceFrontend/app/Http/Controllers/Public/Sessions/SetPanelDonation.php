<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Sessions;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Purchases\DonationLine;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /sessions/{sessionId}/donation`: a choice of the donation line on the member's side of a session's panel
 * (docs/design.md PAY-18, `quotePrice`): a donation item's price with an amount of its own, or "Other
 * amount" with the amount typed. It is quoted with the same lines the side quotes ({@see MemberSides::quote()}),
 * for the people the form carries back and with the code kept; where the quote is answered, the choice is
 * kept for the session ({@see PanelChoices}) in place of one kept before, and the side is drawn again from a
 * fresh quote. Where it is refused, nothing is kept and the server's words are drawn under the line. An
 * amount that cannot be read is sent to nobody. It acts in place ({@see ShowSession::YOURS}). The panel of a
 * person let in with a session walk-in code offers no donation, so a press from it sends nothing.
 */
final readonly class SetPanelDonation
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  MemberSides  $sides  The quote the side draws.
     * @param  PanelChoices  $choices  The code and the donation kept for the session.
     * @param  DonationLine  $donations  What the press chose.
     * @param  WalkInCodes  $walkIns  The session walk-in code kept for the session.
     * @param  FormOutcome  $outcome  Back to the session's page.
     * @param  UrlGenerator  $urls  The session's page.
     */
    public function __construct(
        private ApiClient $api,
        private MemberSides $sides,
        private PanelChoices $choices,
        private DonationLine $donations,
        private WalkInCodes $walkIns,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Choose the donation.
     *
     * @param  Request  $request  The form: the price, the amount typed for "Other amount", and who was ticked.
     * @param  string  $sessionId  The session's id, from the path.
     */
    public function __invoke(Request $request, string $sessionId): RedirectResponse
    {
        $backTo = $this->urls->route('sessions.show', ['sessionId' => $sessionId]);
        if ($this->walkIns->find($sessionId) !== null) {
            return $this->outcome->shown($request, $backTo, ShowSession::YOURS);
        }
        $chosen = $this->donations->chosen($request);
        if ($chosen instanceof ShownRefusal) {
            return $this->outcome->refusedShown($request, $chosen, MemberSide::DONATION_FORM, $backTo);
        }
        $session = $this->api->readSession($sessionId);
        if ($session instanceof Refusal) {
            return $this->outcome->refused($request, $session, 'readSession', MemberSide::DONATION_FORM, $backTo);
        }
        $quote = $this->sides->quote($session, $this->sides->partyOf($session, FormInput::values($request, 'who')), $this->choices->code($sessionId), $chosen);
        if ($quote instanceof Refusal) {
            return $this->outcome->refused($request, $quote, 'quotePrice', MemberSide::DONATION_FORM, $backTo);
        }
        if ($quote !== null) {
            $this->choices->keepDonation($sessionId, $chosen['priceId'], $chosen['amount'], $chosen['currency']);
        }

        return $this->outcome->shown($request, $backTo, ShowSession::YOURS, $request->only(['who']));
    }
}
