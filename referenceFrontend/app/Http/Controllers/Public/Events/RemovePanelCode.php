<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Events;

use App\Services\Admin\FormOutcome;
use App\Services\Purchases\DiscountCodeWords;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `DELETE /events/{eventId}/discountCode`: "Remove" under the discount code applied on the member's side of
 * an event's panel (docs/design.md PAY-17): the code kept for the event is forgotten ({@see PanelChoices}),
 * and the side is drawn again from a fresh quote without it, for the people the form carries back. It asks
 * the server nothing, since nothing was claimed. It acts in place, as Apply does ({@see ShowEvent::YOURS}).
 */
final readonly class RemovePanelCode
{
    /**
     * @param  PanelChoices  $choices  The code kept for the event.
     * @param  FormOutcome  $outcome  Back to the event's page.
     * @param  UrlGenerator  $urls  The event's page.
     */
    public function __construct(
        private PanelChoices $choices,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
    ) {}

    /**
     * Remove the code.
     *
     * @param  Request  $request  The form, with who was ticked.
     * @param  string  $eventId  The event's id, from the path.
     */
    public function __invoke(Request $request, string $eventId): RedirectResponse
    {
        $this->choices->forgetCode($eventId);
        $request->flashOnly(['who']);

        return $this->outcome->done($request, $this->urls->route('events.event', ['eventId' => $eventId]), DiscountCodeWords::REMOVED);
    }
}
