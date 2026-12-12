<?php

declare(strict_types=1);

namespace App\Http\Controllers\Public\Links;

use App\ApiClient\CheckoutsPlugin;
use App\ApiClient\PaymentPluginUse;
use App\ApiClient\RecoveryCaseLine;
use App\ApiClient\Refusal;
use App\ApiClient\SinglePurposeLinkType;
use App\ApiClient\StartCheckoutRequest;
use App\Contracts\RandomSource;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\ChallengePages;
use App\Services\Checkout\CheckoutStarts;
use App\Services\Checkout\CheckoutWords;
use App\Services\Checkout\PaymentChoice;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Psr\Clock\ClockInterface;

/**
 * `POST /pay/{recoveryCaseId}/checkouts`: the press on a pay link's page (docs/design.md PAY-24, SEC-32,
 * D130). With the link's token, it reads the case's invoices again and starts the checkout of what is
 * owed on them, at the plugin chosen of those offered for recurring charges that save a card, since the
 * checkout saves the card entered ({@see PaymentChoice}), saving it, which then replaces the saved one with no
 * reauthentication, with the answer to the check public checkout asks where the press carries one
 * ({@see ChallengePages::answer()}). The browser goes on to the checkout page; once it is paid, the link's token is dropped there.
 * A refusal goes back to the link's page in plain words. Where the browser holds no token for the case, the
 * link's page says to open the link again.
 */
#[RespondsWith(PageReason::Payment)]
final readonly class PayByLink
{
    /** Where the checkout page leads once it is done: the public home, since the link's work is over. */
    public const string BACK_LABEL = 'Done';

    /**
     * @param  LinkApi  $links  The API with the link's token.
     * @param  LinkTokens  $tokens  The link's token.
     * @param  CheckoutStarts  $starts  The plugin, and the checkout kept for its page.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  RandomSource  $random  A fresh key, where the form sent none.
     * @param  ClockInterface  $clock  Now.
     * @param  UrlGenerator  $urls  The pages.
     */
    public function __construct(
        private LinkApi $links,
        private LinkTokens $tokens,
        private CheckoutStarts $starts,
        private RefusalsForPeople $refusals,
        private FormOutcome $outcome,
        private RandomSource $random,
        private ClockInterface $clock,
        private UrlGenerator $urls,
    ) {}

    /**
     * Start the checkout of what the case owes.
     *
     * @param  Request  $request  The form.
     * @param  string  $recoveryCaseId  The case the link is for.
     */
    public function __invoke(Request $request, string $recoveryCaseId): RedirectResponse
    {
        $page = $this->urls->route('payLink.show', ['recoveryCaseId' => $recoveryCaseId], false);
        $sent = $request->request->get(IdempotencyKeys::FIELD);
        $key = is_string($sent) && preg_match('/^[0-9a-f]{32}$/', $sent) === 1 ? $sent : bin2hex($this->random->bytes(16));
        $token = $this->tokens->tokenFor($recoveryCaseId, SinglePurposeLinkType::PayOverdue->value, $this->clock->now()->getTimestamp());
        if ($token === null) {
            return new RedirectResponse($page, 303);
        }
        $api = $this->links->client($token);
        $case = $api->readRecoveryCase($recoveryCaseId);
        if ($case instanceof Refusal) {
            return $this->refused($request, $case, 'readRecoveryCase', $page, $key);
        }
        $plugin = $this->starts->plugin($api, $request, PaymentPluginUse::RecurringCharges, true);
        if (! $plugin instanceof CheckoutsPlugin) {
            return $this->refused($request, $plugin ?? CheckoutWords::noWayToPay(), 'listPaymentPlugins', $page, $key);
        }
        $invoiceIds = array_values(array_unique(array_map(static fn (RecoveryCaseLine $line): string => $line->invoiceId, $case->lines ?? [])));
        $redirect = $this->starts->redirectFor($plugin, $request, $key);
        $started = $api->startCheckout(new StartCheckoutRequest($invoiceIds, $plugin->id, true, $redirect, ChallengePages::answer($request)), $key);
        if ($started instanceof Refusal) {
            return $this->refused($request, $started, 'startCheckout', $page, $key);
        }

        return new RedirectResponse($this->starts->keep($started, $redirect, $this->urls->route('public.home', [], false), self::BACK_LABEL, $recoveryCaseId), 303);
    }

    /**
     * Back to the link's page, with a refusal and the key the press carried put back, and nothing else: the
     * page keeps the key where the outcome is not known ({@see IdempotencyKeys::forForm()}), so a press after
     * an answer that did not arrive repeats that sending and begins no second checkout.
     *
     * @param  Request  $request  The form.
     * @param  Refusal  $refusal  The refusal.
     * @param  string  $operation  The operation refused.
     * @param  string  $page  The link's page.
     * @param  string  $key  The idempotency key the press carried.
     */
    private function refused(Request $request, Refusal $refusal, string $operation, string $page, string $key): RedirectResponse
    {
        return $this->outcome->refusedShown($request, $this->refusals->forPerson($refusal, $operation), ShowPayLink::FORM, $page, [IdempotencyKeys::FIELD => $key]);
    }
}
