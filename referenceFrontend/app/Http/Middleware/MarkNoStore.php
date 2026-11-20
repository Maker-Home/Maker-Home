<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\SignInStore;
use App\Http\Controllers\Public\Events\HeldPurchases;
use App\Http\Controllers\Public\Events\PanelChoices;
use App\Http\Controllers\Public\Events\WalkInCodes;
use App\Http\Controllers\Public\Signing\SigningCodes;
use App\Services\Checkout\CheckoutSessions;
use App\Services\Links\LinkTokens;
use App\Services\Portal\OnboardingSignatureRequests;
use App\Services\Purchases\PurchaseSessions;
use App\Support\Hardware\HardwareKeys;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository;
use Symfony\Component\HttpFoundation\Response;

/**
 * `Cache-Control: no-store` on everything served to a signed-in person (docs/design.md SEC-62), and on
 * everything served to a browser whose session holds what one person typed or started: a form's old
 * input, a seat held, a joining, a checkout, a discount code or donation chosen on an event's panel, a link's token, an event walk-in code, a code to sign the waiver, a code to sign at onboarding, or the key of the hardware the browser is. So neither the browser, nor the front, nor
 * anything between keeps a copy that the next person at a shared computer could open. It is the outermost step of
 * the web group, so an answer the steps inside it make (the forgery check's 419) passes it too, and
 * every address no page has is answered inside that group (bootstrap/app.php). It asks after the page
 * is made, so the answer that signs a person in carries it, and asks whether the request served a
 * signed-in person at any moment, so a page made before the sign-in ended in the request carries it.
 */
final readonly class MarkNoStore
{
    /**
     * The session keys that hold what one person typed or started.
     *
     * @var list<string>
     */
    private const array PERSONAL_KEYS = ['_old_input', HeldPurchases::SESSION, PurchaseSessions::SESSION, CheckoutSessions::SESSION, PanelChoices::SESSION, LinkTokens::SESSION, WalkInCodes::SESSION, SigningCodes::SESSION, OnboardingSignatureRequests::SESSION, HardwareKeys::SESSION];

    /** The hidden context key that notes the session held what a person typed or started. */
    public const string HELD_PERSONAL = 'noStore.heldPersonal';

    /**
     * @param  SignInStore  $store  Whether the request served a signed-in person.
     * @param  Repository  $context  Whether the session held what a person typed or started.
     */
    public function __construct(private SignInStore $store, private Repository $context) {}

    /**
     * Mark the answer when the request served a signed-in person, or its session holds what a person
     * typed or started.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if ($this->store->servedSignedIn() || $this->context->hasHidden(self::HELD_PERSONAL)) {
            $response->headers->set('Cache-Control', 'no-store');
        }

        return $response;
    }

    /**
     * Whether a session holds what a person typed or started, asked just before it is written, while a
     * form's old input drawn by the page is still in it ({@see StartBrowserSession}).
     *
     * @param  Session  $session  The session.
     */
    public static function holdsPersonal(Session $session): bool
    {
        foreach (self::PERSONAL_KEYS as $key) {
            $held = $session->get($key);
            if ($held !== null && $held !== []) {
                return true;
            }
        }

        return false;
    }
}
