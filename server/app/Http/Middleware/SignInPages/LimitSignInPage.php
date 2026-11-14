<?php

declare(strict_types=1);

namespace App\Http\Middleware\SignInPages;

use App\Contracts\People\SignInAddresses;
use App\Enums\Catalogue\RateLimitClass;
use App\Services\RateLimits\SourceLimiter;
use App\Services\SignInPages\AddressFingerprints;
use App\Services\SignInPages\KnownBrowsers;
use App\Services\SignInPages\LinkAddressLimits;
use App\Services\SignInPages\SignIns;
use App\Services\SignInPages\WrongPasswords;
use App\Support\RateLimits\RateLimitTarget;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The rate limit of a sign-in page that is sent something (docs/design.md SEC-7, SEC-14, SEC-20,
 * SEC-63): the sign-in class, counted by Laravel's limiter through the rate limits part, by source
 * always, and by target for a page that emails a link, where the target is the address typed.
 *
 * Counting links by the address they go to means nobody can flood one inbox from many sources: a minute's
 * number by target, and an hour's and a day's ({@see LinkAddressLimits}). The target is the address's
 * keyed fingerprint ({@see AddressFingerprints}), so a refusal's security event names no address. A
 * browser that has signed in before as the person whose address it is is not held to those: it has a
 * day's number of its own, kept under its own mark, so a stranger who knows the address cannot keep its
 * owner from getting a link there; and past the address's numbers one link an interval still goes by the
 * last way in, counted by its source alone. A page that takes a password is counted by source only.
 * Over a limit the answer is the limiter's, with the time to wait, which the pages draw as a page.
 *
 * A counted page that takes a password is held too, by {@see WrongPasswords}, for a short wait after
 * too many wrong ones, and never longer.
 *
 * A signed-in page that emails a link to the person's own sign-in address (a fresh proof's link, a
 * security proof's link) is counted by the browser's sign-in session, which only that person's
 * signed-in browser can spend, and held to a day's number kept under the browser's mark and that address
 * ({@see LinkAddressLimits::overOwn()}): never by the address alone, which anyone who knows it could
 * spend from outside and so keep the owner from proving anything (SEC-63).
 *
 * Declared on a route as `LimitSignInPage::class` alone, with the name of the field that holds the
 * address a link goes to (`LimitSignInPage::class.':address'`), or with {@see OWN_ADDRESS} for the
 * signed-in person's own sign-in address.
 */
final readonly class LimitSignInPage
{
    /** The declaration's word for the signed-in person's own sign-in address. */
    public const string OWN_ADDRESS = '@ownSignInAddress';

    /** The front of the target a link to a signed-in person's own address is counted by, before their sign-in session's id. */
    private const string OWN_LINK_TARGET = 'signInOwnLink:';

    /**
     * @param  SourceLimiter  $limiter  Counts the call against its source and its target.
     * @param  KnownBrowsers  $known  Whether the browser has signed in as the address's person before.
     * @param  SignIns  $signIns  The browser's sign-in, whose session a link to its own address is counted by.
     * @param  LinkAddressLimits  $linkLimits  The hour's and the day's numbers of links to one address.
     * @param  AddressFingerprints  $fingerprints  The one form an address is counted by.
     * @param  SignInAddresses  $signInAddresses  The signed-in person's own sign-in address.
     */
    public function __construct(
        private SourceLimiter $limiter,
        private KnownBrowsers $known,
        private SignIns $signIns,
        private LinkAddressLimits $linkLimits,
        private AddressFingerprints $fingerprints,
        private SignInAddresses $signInAddresses,
    ) {}

    /**
     * Count the call.
     *
     * @param  Request  $request  The request, its connection read.
     * @param  Closure(Request): Response  $next  The page.
     * @param  string  $targetField  The field holding the address a link goes to, {@see OWN_ADDRESS}, or
     *                               empty for none.
     */
    public function handle(Request $request, Closure $next, string $targetField = ''): Response
    {
        $own = null;
        if ($targetField === self::OWN_ADDRESS) {
            $session = $this->signIns->current();
            if ($session !== null) {
                (new RateLimitTarget(self::OWN_LINK_TARGET.$session->public_id))->keepOn($request);
                $own = $this->signInAddresses->of($session->person)?->value;
            }
        }
        if ($own !== null) {
            $over = $this->linkLimits->overOwn($request, $own);
            if ($over !== null) {
                return $over;
            }
        }
        $address = $targetField !== '' && $targetField !== self::OWN_ADDRESS ? $request->input($targetField) : null;
        $address = is_string($address) && trim($address) !== '' ? $address : null;
        if ($address !== null) {
            $over = $this->linkLimits->over($request, $address);
            if ($over !== null) {
                return $over;
            }
            if (! $this->known->hasSignedInAs($request, $address) && ! $this->linkLimits->byLastWay($request, $address)) {
                (new RateLimitTarget(LinkAddressLimits::EVENT_SUBJECT.$this->fingerprints->of($address)))->keepOn($request);
            }
        }
        $counted = $this->limiter->limit(RateLimitClass::SignIn, $request);
        if ($counted instanceof Response) {
            return $counted;
        }
        if ($own !== null) {
            $this->linkLimits->countOwn($request, $own);
        }
        if ($address !== null) {
            $over = $this->linkLimits->count($request, $address);
            if ($over !== null) {
                return $over;
            }
        }

        return $next($request);
    }
}
