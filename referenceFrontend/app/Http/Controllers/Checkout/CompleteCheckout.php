<?php

declare(strict_types=1);

namespace App\Http\Controllers\Checkout;

use App\ApiClient\ApiClient;
use App\ApiClient\CompleteCheckoutRequest;
use App\ApiClient\Refusal;
use App\ApiClient\RefusalCode;
use App\ApiClient\RefusalError;
use App\Contracts\RandomSource;
use App\Enums\PageReason;
use App\Services\Admin\FormOutcome;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\CheckoutSessions;
use App\Services\Checkout\KeptCheckout;
use App\Support\Admin\IdempotencyKeys;
use App\Support\Admin\RespondsWith;
use App\Support\Api\ShownRefusal;
use Illuminate\Contracts\Routing\UrlGenerator;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * `POST /checkout/{checkoutId}/completions`: the press that pays (decisions 23 and 58 of the phase 2
 * plan, docs/design.md PAY-2, D222). The checkout page's script puts what the payment company's fields gave
 * into the form's one field, `entry`, as the plugin's own script answered it, and this passes it on to
 * `completeCheckout` unread, with the checkout's secret from this browser's session. The browser goes back
 * to the checkout page, which waits for the payment and says what came of it. The entry is kept nowhere and
 * drawn back nowhere; it never holds a card's number, since card details are typed only into the payment
 * company's own fields. A checkout this browser's session did not start is not found. The same press twice
 * completes it once: the API answers a checkout completed already as it stands.
 */
#[RespondsWith(PageReason::Payment)]
final readonly class CompleteCheckout
{
    /** The form's field that carries what the fields gave, as JSON. */
    public const string ENTRY_FIELD = 'entry';

    /** The longest entry passed on, in bytes. */
    public const int LONGEST_ENTRY = 20000;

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
     * Complete the checkout.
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
        $key = $this->keyOf($request);
        $given = $request->request->get(self::ENTRY_FIELD);
        $entry = is_string($given) && strlen($given) <= self::LONGEST_ENTRY ? json_decode($given) : null;
        if (! $entry instanceof \stdClass) {
            return $this->refused($request, $kept, self::nothingEntered(), $key);
        }

        return self::complete($this->api, $this->refusals, $this->outcome, $request, $this->urls, $kept, $entry, $key);
    }

    /**
     * Pass an entry on to `completeCheckout`, and send the browser to the checkout page, with the refusal
     * where there is one. A refusal puts back the key the completion was sent under and nothing else, the
     * entry never: the page keeps it where the outcome is not known ({@see IdempotencyKeys::forForm()}),
     * so a press after an answer that did not arrive repeats that sending.
     *
     * @param  ApiClient  $api  The API.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  FormOutcome  $outcome  How the write is answered: the one path.
     * @param  Request  $request  The form, or the browser's return from the payment company.
     * @param  UrlGenerator  $urls  The checkout page.
     * @param  KeptCheckout  $kept  The checkout, with its secret.
     * @param  \stdClass  $entry  What the fields, or the company's page, gave, as one object.
     * @param  string  $idempotencyKey  The key the completion is sent once under.
     */
    public static function complete(ApiClient $api, RefusalsForPeople $refusals, FormOutcome $outcome, Request $request, UrlGenerator $urls, KeptCheckout $kept, #[\SensitiveParameter] \stdClass $entry, string $idempotencyKey): RedirectResponse
    {
        $completed = $api->completeCheckout($kept->id, new CompleteCheckoutRequest($kept->secret, $entry), $idempotencyKey);
        $page = $urls->route('checkout.show', ['checkoutId' => $kept->id], false);

        return $completed instanceof Refusal
            ? $outcome->refusedShown($request, $refusals->forPerson($completed, 'completeCheckout'), ShowCheckout::FORM, $page, [IdempotencyKeys::FIELD => $idempotencyKey])
            : $outcome->showKept($page);
    }

    /**
     * The key the form sent, where it is one of the form's own, and otherwise a fresh one.
     *
     * @param  Request  $request  The form.
     */
    private function keyOf(Request $request): string
    {
        $sent = $request->request->get(IdempotencyKeys::FIELD);

        return is_string($sent) && preg_match('/^[0-9a-f]{32}$/', $sent) === 1 ? $sent : bin2hex($this->random->bytes(16));
    }

    /**
     * Back to the checkout page with a refusal, and the key the press carried put back.
     *
     * @param  Request  $request  The form.
     * @param  KeptCheckout  $kept  The checkout.
     * @param  Refusal  $refusal  The refusal.
     * @param  string  $key  The idempotency key the press carried.
     */
    private function refused(Request $request, KeptCheckout $kept, Refusal $refusal, string $key): RedirectResponse
    {
        return $this->outcome->refusedShown($request, $this->refusals->forPerson($refusal, 'completeCheckout'), ShowCheckout::FORM, $this->urls->route('checkout.show', ['checkoutId' => $kept->id], false), [IdempotencyKeys::FIELD => $key]);
    }

    /**
     * The refusal of a press whose fields gave nothing, as when the page's script did not run.
     */
    private static function nothingEntered(): Refusal
    {
        return new Refusal(new RefusalError(
            RefusalCode::InvalidArgument->value,
            'The payment fields sent nothing, so nothing was charged. Fill them in and press the button again. The fields need JavaScript enabled.',
            'The form carried no entry that is a JSON object.',
            [],
            null,
            null,
            null, null, null, null,
            null,
            null,
            null,
            null,
            null,
            null,
        ));
    }
}
