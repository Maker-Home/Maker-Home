<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\Services\Admin\FormOutcome;
use App\Services\Purchases\DiscountCodeWords;
use App\Support\Admin\FormInput;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `PUT /events/{eventId}/discountCode`: "Apply" on the member's side of an event's panel (docs/design.md
 * PAY-17, `quotePrice`). The code typed is quoted with the same lines the side quotes ({@see MemberSides::quote()}),
 * for the people the form carries back and with the donation kept; where the quote is answered, the code
 * is kept for the event ({@see PanelChoices}) and the side is drawn again from a fresh quote. Where it is
 * refused (`codeRefused`, `overLimit` and any other), nothing is kept, and the server's words are drawn
 * under the field with what was typed, the old total standing. It charges nothing and claims nothing. It
 * acts in place, redrawing the side ({@see ShowEvent::YOURS}). The panel of a person let in with an event
 * walk-in code offers no code, so a press from it sends nothing.
 */
final readonly class ApplyPanelCode
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  MemberSides  $sides  The quote the side draws.
     * @param  PanelChoices  $choices  The code and the donation kept for the event.
     * @param  WalkInCodes  $walkIns  The event walk-in code kept for the event.
     * @param  FormOutcome  $outcome  Back to the event's page.
     * @param  UrlGenerator  $urls  The event's page.
     */
    public function __construct(
        private ApiClient $api,
        private MemberSides $sides,
        private PanelChoices $choices,
        private WalkInCodes $walkIns,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Apply the code.
     *
     * @param  Request  $request  The form, with the code typed and who was ticked.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $backTo = $this->urls->route('events.event', ['eventId' => $eventId]);
        if ($this->walkIns->find($eventId) !== null) {
            return $this->outcome->shown($request, $backTo, ShowEvent::YOURS);
        }
        $event = $this->api->readEvent($eventId);
        if ($event instanceof Refusal) {
            return $this->outcome->refused($request, $event, 'readEvent', MemberSide::CODE_FORM, $backTo);
        }
        $code = DiscountCodeWords::typed($request);
        $quote = $this->sides->quote($event, $this->sides->partyOf($event, FormInput::values($request, 'who')), $code, $this->choices->donation($eventId));
        if ($quote instanceof Refusal) {
            return $this->outcome->refused($request, $quote, 'quotePrice', MemberSide::CODE_FORM, $backTo);
        }
        if ($quote === null) {
            return $this->outcome->shown($request, $backTo, ShowEvent::YOURS, $request->only(['who']));
        }
        $this->choices->keepCode($eventId, $code);

        return $this->outcome->shown($request, $backTo, ShowEvent::YOURS, $request->only(['who']));
    }
}
