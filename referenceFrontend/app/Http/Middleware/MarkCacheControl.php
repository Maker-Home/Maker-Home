<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\SignInStore;
use App\Http\Controllers\Public\Sessions\HeldPurchases;
use App\Http\Controllers\Public\Sessions\PanelChoices;
use App\Http\Controllers\Public\Sessions\WalkInCodes;
use App\Http\Controllers\Public\Signing\SigningCodes;
use App\Services\Checkout\CheckoutSessions;
use App\Services\Links\LinkTokens;
use App\Services\Portal\OnboardingSignatureRequests;
use App\Services\Purchases\PurchaseSessions;
use App\Support\Admin\Face;
use App\Support\Hardware\HardwareKeys;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * How a browser and everything between may keep each answer of the web group (docs/design.md SEC-62).
 *
 * - An answer of the admin area, every route named `admin.*` (each route file under /admin names its
 *   routes so, the files they serve included), is never stored: `no-store`, whoever asked. A page shared
 *   by every face and drawn in the admin's marks itself so ({@see self::forFace()}).
 * - An answer to a signed-in person anywhere else, or to a browser whose session holds what one person
 *   typed or started (a form's old input, a seat held, a joining, a checkout, a discount code or donation
 *   chosen on a session's panel, a link's token, a session walk-in code, a code to sign at a class's check-in, a code
 *   to sign at onboarding, or the key of the hardware the browser is), is `private`: kept by that
 *   person's own browser at most, never by the front or any shared cache along the way. A page, and any
 *   file that does not say otherwise, is `private, no-cache`, so the browser asks the site again before
 *   showing it. A file whose controller marked it `private` and `immutable`, served at an address that
 *   changes when the file does (the person's own picture), keeps that mark and is fetched once. An answer
 *   its controller marked `no-store` keeps it. Nothing is ever widened to `public`.
 * - Anything else (a public page drawn for a visitor with nothing personal in the session) is left as
 *   its controller made it.
 *
 * `private`, `no-cache` and `no-store` are RFC 9111's (sections 5.2.2.7, 5.2.2.4, 5.2.2.5,
 * https://www.rfc-editor.org/rfc/rfc9111); the front does not store an answer marked `private` or
 * `no-store` (https://developers.cloudflare.com/cache/concepts/cache-control/).
 *
 * It is the outermost step of the web group, so an answer the steps inside it make (the forgery check's
 * 419) passes it too, and every address no page has is answered inside that group (bootstrap/app.php).
 * It asks after the page is made, so the answer that signs a person in carries it, and asks whether the
 * request served a signed-in person at any moment, so a page made before the sign-in ended in the
 * request carries it.
 */
final readonly class MarkCacheControl
{
    /**
     * The session keys that hold what one person typed or started.
     *
     * @var list<string>
     */
    private const array PERSONAL_KEYS = ['_old_input', HeldPurchases::SESSION, PurchaseSessions::SESSION, CheckoutSessions::SESSION, PanelChoices::SESSION, LinkTokens::SESSION, WalkInCodes::SESSION, SigningCodes::SESSION, OnboardingSignatureRequests::SESSION, HardwareKeys::SESSION];

    /** The routes of the admin area, by name. */
    public const string ADMIN_ROUTES = 'admin.*';

    /** How an answer of the admin area is kept: never. */
    public const string NOT_KEPT = 'no-store';

    /** How one person's page or file is kept: by their own browser, which asks the site again before showing it. */
    public const string PRIVATE = 'private, no-cache';

    /** The hidden context key that notes the session held what a person typed or started. */
    public const string HELD_PERSONAL = 'cacheControl.heldPersonal';

    /**
     * @param  SignInStore  $store  Whether the request served a signed-in person.
     * @param  Repository  $context  Whether the session held what a person typed or started.
     */
    public function __construct(private SignInStore $store, private Repository $context) {}

    /**
     * Mark an answer of the admin area never to be stored, and an answer that is one person's as theirs
     * alone.
     *
     * @param  Request  $request  The request, whose route says whether it is of the admin area.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $route = $request->route();
        if ($route instanceof Route && $route->named(self::ADMIN_ROUTES)) {
            $response->headers->set('Cache-Control', self::NOT_KEPT);

            return $response;
        }
        if (! $this->store->servedSignedIn() && ! $this->context->hasHidden(self::HELD_PERSONAL)) {
            return $response;
        }
        $headers = $response->headers;
        $keptAsMarked = $headers->hasCacheControlDirective('no-store')
            || ($headers->hasCacheControlDirective('private') && $headers->hasCacheControlDirective('immutable'));
        if (! $keptAsMarked) {
            $headers->set('Cache-Control', self::PRIVATE);
        }

        return $response;
    }

    /**
     * The mark of a page shared by every face, drawn in the face of the form or page it serves: in the
     * admin's face it is a page of the admin area, never stored; in any other this middleware marks it.
     *
     * @param  Face  $face  The face the page is drawn in.
     * @return array<string, string> The headers to give the page.
     */
    public static function forFace(Face $face): array
    {
        return $face === Face::Admin ? ['Cache-Control' => self::NOT_KEPT] : [];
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
