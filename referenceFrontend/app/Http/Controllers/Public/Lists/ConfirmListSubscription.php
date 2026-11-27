<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Lists;

use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SinglePurposeLinkType;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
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
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  ClockInterface  $clock  Now.
     * @param  UrlGenerator  $urls  The link's page.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private RefusalsForPeople $refusals,
        private FormOutcome $outcome,
        private ClockInterface $clock,
        private UrlGenerator $urls,
    ) {}

    /**
     * Confirm it.
     *
     * @param  Request  $request  The press.
     * @param  string  $requestId  The sign-up the link is for.
     */
    public function __invoke(Request $request, string $requestId): RedirectResponse
    {
        $page = $this->urls->route('lists.confirmation', ['requestId' => $requestId], false);
        $token = $this->tokens->tokenFor($requestId, SinglePurposeLinkType::ConfirmSubscription->value, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return $this->outcome->showKept($page);
        }
        $confirmed = $this->links->client($token)->confirmListSubscription();
        if ($confirmed instanceof Refusal) {
            $shown = $this->refusals->forPerson($confirmed, 'confirmListSubscription');
            if ($shown->knownCode() === RefusalCode::NoCredential) {
                // The token stopped: the sign-up ran out, or it is confirmed already.
                $this->tokens->forget($requestId, SinglePurposeLinkType::ConfirmSubscription->value);
            }

            return $this->outcome->refusedShown($request, $shown, ShowListConfirmation::FORM, $page, []);
        }
        $this->tokens->forget($requestId, SinglePurposeLinkType::ConfirmSubscription->value);

        return $this->outcome->done($request, $page, 'You are subscribed to '.$confirmed->name.'. Thank you.');
    }
}
