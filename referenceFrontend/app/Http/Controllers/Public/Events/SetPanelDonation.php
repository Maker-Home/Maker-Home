<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\AdminFeedback;
use App\Services\Admin\FormOutcome;
use App\Services\Purchases\DonationLine;
use App\Support\Admin\FormInput;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /events/{eventId}/donation`: a choice of the donation line on the member's side of an event's panel
 * (docs/design.md PAY-18, `quotePrice`): a donation item's price with an amount of its own, or "Other
 * amount" with the amount typed. It is quoted with the same lines the side quotes ({@see MemberSides::quote()}),
 * for the people the form carries back and with the code kept; where the quote is answered, the choice is
 * kept for the event ({@see PanelChoices}) in place of one kept before, and the side is drawn again from a
 * fresh quote. Where it is refused, nothing is kept and the server's words are drawn under the line. An
 * amount that cannot be read is sent to nobody. It acts in place ({@see ShowEvent::YOURS}). The panel of a
 * person let in with an event walk-in code offers no donation, so a press from it sends nothing.
 */
final readonly class SetPanelDonation
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  MemberSides  $sides  The quote the side draws.
     * @param  PanelChoices  $choices  The code and the donation kept for the event.
     * @param  DonationLine  $donations  What the press chose.
     * @param  WalkInCodes  $walkIns  The event walk-in code kept for the event.
     * @param  FormOutcome  $outcome  Back to the event's page.
     * @param  AdminFeedback  $feedback  Where a choice that cannot be read is kept for the page.
     * @param  UrlGenerator  $urls  The event's page.
     */
    public function __construct(
        private ApiClient $api,
        private MemberSides $sides,
        private PanelChoices $choices,
        private DonationLine $donations,
        private WalkInCodes $walkIns,
        private FormOutcome $outcome,
        private AdminFeedback $feedback,
        private UrlGenerator $urls,
    ) {}

    /**
     * Choose the donation.
     *
     * @param  Request  $request  The form: the price, the amount typed for "Other amount", and who was ticked.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $backTo = $this->urls->route('events.event', ['eventId' => $eventId]);
        if ($this->walkIns->find($eventId) !== null) {
            return new RedirectResponse($backTo, 303);
        }
        $chosen = $this->donations->chosen($request);
        if ($chosen instanceof ShownRefusal) {
            $this->feedback->refused($chosen, MemberSide::DONATION_FORM);
            $request->flashExcept(['_token']);

            return new RedirectResponse($backTo, 303);
        }
        $event = $this->api->readEvent($eventId);
        if ($event instanceof Refusal) {
            return $this->outcome->refused($request, $event, 'readEvent', MemberSide::DONATION_FORM, $backTo);
        }
        $quote = $this->sides->quote($event, $this->sides->partyOf($event, FormInput::values($request, 'who')), $this->choices->code($eventId), $chosen);
        if ($quote instanceof Refusal) {
            return $this->outcome->refused($request, $quote, 'quotePrice', MemberSide::DONATION_FORM, $backTo);
        }
        $request->flashOnly(['who']);
        if ($quote !== null) {
            $this->choices->keepDonation($eventId, $chosen['priceId'], $chosen['amount'], $chosen['currency']);
        }

        return new RedirectResponse($backTo, 303);
    }
}
