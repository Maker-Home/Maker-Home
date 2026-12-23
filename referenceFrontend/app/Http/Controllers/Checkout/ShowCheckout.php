<?php

declare(strict_types=1);

namespace App\Http\Controllers\Checkout;

use App\ApiClient\ApiClient;
use App\ApiClient\CheckoutPurpose;
use App\ApiClient\CheckoutsCheckout;
use App\ApiClient\CheckoutsScript;
use App\ApiClient\CheckoutsState;
use App\ApiClient\PaymentPresentationType;
use App\ApiClient\Refusal;
use App\ApiClient\SinglePurposeLinkType;
use App\Contracts\RandomSource;
use App\Services\Api\RefusalsForPeople;
use App\Services\Checkout\ChallengePages;
use App\Services\Checkout\CheckoutPageHosts;
use App\Services\Checkout\CheckoutSessions;
use App\Services\Checkout\CheckoutWait;
use App\Services\Checkout\KeptCheckout;
use App\Services\Links\LinkApi;
use App\Services\Links\LinkTokens;
use App\Services\SignIn\SignedInSession;
use App\Support\Admin\FormFaults;
use App\Support\Admin\IdempotencyKeys;
use Illuminate\Contracts\Session\Session;
use Illuminate\Contracts\View\Factory;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Psr\Clock\ClockInterface;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

/**
 * `GET /checkout/{checkoutId}`: the one page every payment goes through (PAY-2, PAY-16, PAY-24, SEC-18,
 * SEC-19). It shows what is paid and draws the checkout as it stands, read with its secret, which stays in
 * this browser's session: open with the payment company's fields, mounted by the plugin's own script served
 * from the frontend's address with its integrity value, the answer's policy allowing the hosts the plugin
 * names and a nonce where the presentation names the attribute the company's script reads one from; open
 * at the company's own page, as a link the payer presses, since no form may lead to another site; pending,
 * read a few times a moment apart and then a sentence with a link that checks again; or settled, what came
 * of it in plain words, a failure offering another try. A checkout that saves a card says so in those words.
 * A succeeded checkout drops the pay link's token it was started from, and a purchase's goes straight back
 * to the purchase's own page. A person signed in sees the member's layout and anyone else the public one. A
 * checkout this browser's session did not start is not found, whatever id the address names.
 */
final readonly class ShowCheckout
{
    /** The page's title. */
    public const string TITLE = 'Payment';

    /** The name of the page's forms, for a refusal shown above them. */
    public const string FORM = 'checkout';

    /** What a press on a checkout this browser did not start is answered with, on the site's home. */
    public const string NOT_HERE = 'That payment is not open in this browser.';

    /** The session key that says the person came back from a company's page without going through with it. */
    public const string TURNED_BACK = 'checkout.turnedBack';

    /** How many seconds the page waits before checking a payment that is not settled again. */
    public const int CHECK_AGAIN_SECONDS = 3;

    /**
     * @param  ApiClient  $api  The API, for the checkout's public reads.
     * @param  CheckoutSessions  $checkouts  The checkouts this session started.
     * @param  CheckoutWait  $wait  The wait for a payment to settle.
     * @param  LinkTokens  $links  The tokens of the links a checkout was started from.
     * @param  LinkApi  $linkApi  The API as a link's token reaches it.
     * @param  RefusalsForPeople  $refusals  A refusal as a person reads it.
     * @param  IdempotencyKeys  $keys  The key a form sends once.
     * @param  ClockInterface  $clock  Now.
     * @param  Session  $session  What the last form left.
     * @param  Factory  $views  Blade.
     * @param  RandomSource  $random  Where a page's nonce comes from.
     * @param  SignedInSession  $signedIn  Whether a person is signed in here, which picks the page's layout.
     */
    public function __construct(
        private ApiClient $api,
        private CheckoutSessions $checkouts,
        private CheckoutWait $wait,
        private LinkTokens $links,
        private LinkApi $linkApi,
        private RefusalsForPeople $refusals,
        private IdempotencyKeys $keys,
        private ClockInterface $clock,
        private Session $session,
        private Factory $views,
        private RandomSource $random,
        private SignedInSession $signedIn,
    ) {}

    /**
     * The page.
     *
     * @param  Request  $request  The request, which the page's hosts are allowed on.
     * @param  string  $checkoutId  The checkout's id.
     *
     * @throws NotFoundHttpException When this session did not start the checkout.
     */
    public function __invoke(Request $request, string $checkoutId): Response|RedirectResponse
    {
        $kept = $this->checkouts->find($checkoutId) ?? throw new NotFoundHttpException;
        $read = $this->wait->checkout($this->api, $kept);
        $script = null;
        $nonce = null;
        $nonceAttribute = null;
        if ($read instanceof CheckoutsCheckout && $read->state === CheckoutsState::Open && $kept->presentation?->type === PaymentPresentationType::Fields) {
            $script = $this->api->readPaymentPluginCheckoutScript($read->pluginId);
            if ($script instanceof CheckoutsScript) {
                CheckoutPageHosts::allow($request, $kept->presentation->hosts, $script->hosts);
                $nonceAttribute = CheckoutPageHosts::nonceAttribute($kept->presentation->nonceAttribute);
                if ($nonceAttribute !== null) {
                    $nonce = CheckoutPageHosts::makeNonce($this->random);
                    CheckoutPageHosts::allowNonce($request, $nonce);
                }
            }
        }
        // A try begins the checkout again at its plugin, so it passes the check a public start passes.
        $challenge = $read instanceof CheckoutsCheckout && $read->state === CheckoutsState::Failed ? ChallengePages::shown($request, $this->api->readCheckoutState()) : null;
        if ($read instanceof CheckoutsCheckout && $read->state === CheckoutsState::Succeeded) {
            $this->dropLink($kept);
            if ($read->purpose === CheckoutPurpose::Purchase) {
                return new RedirectResponse($kept->backTo, 303);
            }
        }

        return new Response($this->views->make('checkout.show', [
            'kept' => $kept,
            'signedIn' => $this->signedIn->isSignedIn(),
            'checkout' => $read instanceof CheckoutsCheckout ? $read : null,
            'readRefusal' => $read instanceof Refusal ? $this->refusals->forPerson($read, 'readCheckout') : null,
            'script' => $script instanceof CheckoutsScript ? $script : null,
            'scriptRefusal' => $script instanceof Refusal ? $this->refusals->forPerson($script, 'readPaymentPluginCheckoutScript') : null,
            'nonce' => $nonce,
            'nonceAttribute' => $nonceAttribute,
            'turnedBack' => $this->session->pull(self::TURNED_BACK) === true,
            'faults' => FormFaults::fromSession($this->session),
            'idempotencyKey' => $this->keys->forForm($request, self::FORM),
            'checkAgainSeconds' => self::CHECK_AGAIN_SECONDS,
            'challenge' => $challenge,
            'forPurchase' => $read instanceof CheckoutsCheckout && $read->purpose === CheckoutPurpose::Purchase,
        ])->render(), 200, ['Cache-Control' => 'no-store, private']);
    }

    /**
     * End the session of the pay link a checkout was started from, once it has succeeded: the link's one
     * thing is done. Where the API cannot end it now, the token is still forgotten here, and runs out by
     * itself.
     *
     * @param  KeptCheckout  $kept  The checkout.
     */
    private function dropLink(KeptCheckout $kept): void
    {
        if ($kept->linkRecordId === null) {
            return;
        }
        $type = SinglePurposeLinkType::PayOverdue->value;
        $token = $this->links->tokenFor($kept->linkRecordId, $type, $this->clock->now()->getTimestamp());
        if ($token !== null) {
            $this->linkApi->client($token)->endLinkSession();
        }
        $this->links->forget($kept->linkRecordId, $type);
    }
}
