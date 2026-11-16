<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Lists;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Psr\Clock\ClockInterface;

/**
 * `POST /lists/confirmations/{requestId}`: the press that confirms a sign-up to a mailing list
 * (docs/design.md MSG-5, SEC-32, `confirmListSubscription`), with the link's token and never a signed-in
 * person's. The address is on the list from then on, the link's work is done and its token is dropped
 * here. Back to the link's page, which says which list it is, or shows the API's refusal. Where this
 * browser holds no token for the sign-up, the page says to open the link again.
 */
final readonly class ConfirmListSubscription
{
    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  AdminFeedback  $feedback  The sentence or the refusal for the page.
     * @param  ClockInterface  $clock  Now.
     * @param  UrlGenerator  $urls  The link's page.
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
     * Confirm it.
     *
     * @param  string  $requestId  The sign-up the link is for.
     */
    public function __invoke(string $requestId): RedirectResponse
    {
        $page = new RedirectResponse($this->urls->route('lists.confirmation', ['requestId' => $requestId], false), 303);
        $token = $this->tokens->tokenFor($requestId, SinglePurposeLinkType::ConfirmSubscription->value, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return $page;
        }
        $confirmed = $this->links->client($token)->confirmListSubscription();
        if ($confirmed instanceof Refusal) {
            $shown = $this->refusals->forPerson($confirmed, 'confirmListSubscription');
            if ($shown->knownCode() === RefusalCode::NoCredential) {
                // The token stopped: the sign-up ran out, or it is confirmed already.
                $this->tokens->forget($requestId, SinglePurposeLinkType::ConfirmSubscription->value);
            }
            $this->feedback->refused($shown, ShowListConfirmation::FORM);

            return $page;
        }
        $this->tokens->forget($requestId, SinglePurposeLinkType::ConfirmSubscription->value);
        $this->feedback->done('You are subscribed to '.$confirmed->name.'. Thank you.');

        return $page;
    }
}
