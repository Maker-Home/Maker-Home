<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\SaveLink;

use App\ApiClient\CheckoutsPlugin;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\SinglePurposeLinkType;
use App\ApiClient\StartMethodRequestCheckoutRequest;
use App\Contracts\RandomSource;
use App\Services\Admin\AdminFeedback;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\CheckoutWords;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * `POST /saveCard/{methodRequestId}/checkouts`: the press on the page a link that saves a card opens
 * (docs/design.md PAY-49, SEC-32, D130). With the link's token, it starts the checkout that saves a card
 * and charges nothing (`startMethodRequestCheckout`), at the first plugin on offer that saves one, and the
 * browser goes on to the checkout page, which leads to the public home once it is done and then forgets
 * the link's token. Where the link no longer works, or a card is saved already, the browser goes to the
 * page that says the link no longer works; any other refusal goes back to the link's page in plain words.
 * Where the browser holds no token for the request, the link's page says to open the link again.
 */
final readonly class SaveCardByLink
{
    /** What the way back from the checkout page says: the link's work is over. */
    public const string BACK_LABEL = 'Done';

    /** The refusals after which the link does not work. */
    private const array NOT_WORKING = [RefusalCode::MethodAlreadySaved, RefusalCode::NoCredential, RefusalCode::LinkRefused, RefusalCode::NotFound];

    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  CheckoutStarts  $starts  The plugin, and the checkout kept for its page.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  AdminFeedback  $feedback  The refusal for the link's page.
     * @param  RandomSource  $random  A fresh key, where the form sent none.
     * @param  ClockInterface  $clock  Now.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private CheckoutStarts $starts,
        private RefusalsForPeople $refusals,
        private AdminFeedback $feedback,
        private RandomSource $random,
        private ClockInterface $clock,
        private UrlGenerator $urls,
    ) {}

    /**
     * Start the checkout that saves a card.
     *
     * @param  Request  $request  The form.
     * @param  string  $methodRequestId  The request the link is for.
     */
    public function __invoke(Request $request, string $methodRequestId): RedirectResponse
    {
        $page = $this->urls->route('saveLink.show', ['methodRequestId' => $methodRequestId], false);
        $token = $this->tokens->tokenFor($methodRequestId, SinglePurposeLinkType::SaveMethod->value, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return new RedirectResponse($page, 303);
        }
        $api = $this->links->client($token);
        $plugin = $this->starts->plugin($api, null, true);
        if (! $plugin instanceof CheckoutsPlugin) {
            return $this->refused($plugin ?? CheckoutWords::noWayToPay(), 'listPaymentPlugins', $page);
        }
        $sent = $request->request->get(IdempotencyKeys::FIELD);
        $key = is_string($sent) && preg_match('/^[0-9a-f]{32}$/', $sent) === 1 ? $sent : bin2hex($this->random->bytes(16));
        $redirect = $this->starts->redirectFor($plugin, $request, $key);
        $started = $api->startMethodRequestCheckout(new StartMethodRequestCheckoutRequest($plugin->id, $redirect), $key);
        if ($started instanceof Refusal) {
            if (in_array(RefusalCode::tryFrom($started->error->code), self::NOT_WORKING, true)) {
                $this->tokens->forget($methodRequestId, SinglePurposeLinkType::SaveMethod->value);

                return new RedirectResponse($this->urls->route('saveLink.notWorking', [], false), 303);
            }

            return $this->refused($started, 'startMethodRequestCheckout', $page);
        }

        return new RedirectResponse($this->starts->keep($started, $redirect, $this->urls->route('public.home', [], false), self::BACK_LABEL, $methodRequestId, SinglePurposeLinkType::SaveMethod->value), 303);
    }

    /**
     * Back to the link's page, with a refusal.
     *
     * @param  Refusal  $refusal  The refusal.
     * @param  string  $operation  The operation refused.
     * @param  string  $page  The link's page.
     */
    private function refused(Refusal $refusal, string $operation, string $page): RedirectResponse
    {
        $this->feedback->refused($this->refusals->forPerson($refusal, $operation), ShowSaveLink::FORM);

        return new RedirectResponse($page, 303);
    }
}
