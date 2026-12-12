<?php

declare(strict_types=1);

namespace App\Http\Controllers\Checkout;

use App\ApiClient\ApiClient;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RetryCheckoutRequest;
use App\Contracts\RandomSource;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\ChallengePages;
use App\Services\Checkout\CheckoutSessions;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /checkout/{checkoutId}/retries`: try a payment that did not go through again (docs/design.md
 * PAY-24, decision 23 of the phase 2 plan). `retryCheckout` begins it again at its plugin, for what it was
 * begun for, and answers it open with a fresh way to show it, which this session keeps in place of the old
 * one; its secret stays the same. The press sends the answer to the check public checkout asks, where it
 * carries one ({@see ChallengePages::answer()}). The browser goes back to the checkout page, with the fields again. A
 * refusal puts back the key the press was sent under and nothing else, the answer to the check never, so a
 * press after an answer that did not arrive repeats that sending ({@see IdempotencyKeys::forForm()}). A
 * checkout this browser's session did not start is not found.
 */
#[RespondsWith(PageReason::Payment)]
final readonly class RetryCheckout
{
    /**
     * @param  ApiClient  $api  The API.
     * @param  CheckoutSessions  $checkouts  The checkouts this session started.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  UrlGenerator  $urls  The checkout page.
     * @param  RandomSource  $random  A fresh key, where the form sent none.
     */
    public function __construct(
        private ApiClient $api,
        private CheckoutSessions $checkouts,
        private RefusalsForPeople $refusals,
        private FormOutcome $outcome,
        private UrlGenerator $urls,
        private RandomSource $random,
    ) {}

    /**
     * Begin the checkout again.
     *
     * @param  Request  $request  The form.
     * @param  string  $checkoutId  The checkout's id.
     */
    public function __invoke(Request $request, string $checkoutId): RedirectResponse
    {
        $kept = $this->checkouts->find($checkoutId);
        if ($kept === null) {
            return $this->outcome->refusedShown($request, new ShownRefusal(RefusalCode::NotFound->value, ShowCheckout::NOT_HERE), null, '/', []);
        }
        $sent = $request->request->get(IdempotencyKeys::FIELD);
        $key = is_string($sent) && preg_match('/^[0-9a-f]{32}$/', $sent) === 1 ? $sent : bin2hex($this->random->bytes(16));
        $retried = $this->api->retryCheckout($kept->id, new RetryCheckoutRequest($kept->secret, ChallengePages::answer($request)), $key);
        $page = $this->urls->route('checkout.show', ['checkoutId' => $kept->id], false);
        if ($retried instanceof Refusal) {
            return $this->outcome->refusedShown($request, $this->refusals->forPerson($retried, 'retryCheckout'), ShowCheckout::FORM, $page, [IdempotencyKeys::FIELD => $key]);
        }
        $this->checkouts->keep($kept->shownAs($retried->presentation ?? $kept->presentation));

        return $this->outcome->showKept($page);
    }
}
