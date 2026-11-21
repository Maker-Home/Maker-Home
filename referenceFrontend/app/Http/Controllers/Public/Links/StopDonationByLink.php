<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Links;

use App\ApiClient\RecurringItem;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Admin\RecordTags;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * `PUT /donate/stop/{recurringItemId}/ending`: Stop donation, the press on a stop link's page
 * (docs/design.md PAY-18, SEC-32, `endRecurringItem`), sent with the link's token and the donation's
 * version tag the page was drawn with ({@see RecordTags}). Once stopped the link's
 * token is dropped, since the link works no more, and the page says the donation is stopped. A refusal
 * goes back to the page in the server's words. Where the browser holds no token for it, the page says to
 * open the link again.
 */
final readonly class StopDonationByLink
{
    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  AdminFeedback  $feedback  What the page says next.
     * @param  ClockInterface  $clock  Now.
     * @param  UrlGenerator  $urls  The page.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private RefusalsForPeople $refusals,
        private AdminFeedback $feedback,
        private ClockInterface $clock,
        private UrlGenerator $urls,
    ) {}

    /**
     * Stop the donation.
     *
     * @param  Request  $request  The press, with the donation's tag the page was drawn with.
     * @param  string  $recurringItemId  The recurring item the link is for.
     */
    public function __invoke(Request $request, string $recurringItemId): RedirectResponse
    {
        $page = new RedirectResponse($this->urls->route('donate.stop.show', ['recurringItemId' => $recurringItemId], false), 303);
        $type = SinglePurposeLinkType::StopDonation->value;
        $token = $this->tokens->tokenFor($recurringItemId, $type, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return $page;
        }
        $etag = RecordTags::sent($request);
        $stopped = $etag === null ? null : $this->links->client($token)->endRecurringItem($recurringItemId, $etag);
        if (! $stopped instanceof RecurringItem) {
            $this->feedback->refused($stopped === null ? $this->refusals->untagged('endRecurringItem') : $this->refusals->forPerson($stopped, 'endRecurringItem'), ShowStopDonationLink::FORM);
            $request->flashOnly([RecordTags::FIELD]);

            return $page;
        }
        $this->tokens->forget($recurringItemId, $type);
        $this->feedback->done(ShowStopDonationLink::STOPPED);

        return $page;
    }
}
