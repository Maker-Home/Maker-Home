<?php

declare(strict_types=1);

namespace App\Http\Middleware\SignInPages;

use App\Contracts\People\SignInAddressRepository;
use App\Contracts\RateLimits\FailureLimit;
use App\Enums\Catalogue\CountedBy;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\RefusalType;
use App\Services\RateLimits\SourceLimiter;
use App\Services\SignIn\TokenEndpointLimiter;
use App\Services\SignInPages\AddressFingerprints;
use App\Services\SignInPages\LinkAddressLimits;
use App\Services\SignInPages\SignInLinkLimits;
use App\Services\SignInPages\SignIns;
use App\Services\SignInPages\WrongPasswords;
use App\Support\Api\FailedResponse;
use App\Support\Api\RefusalResponse;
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
 * A counted page also limits failures, as every class does ({@see FailureLimit}): once the page has
 * answered, its call is counted as a failure of the sign-in class against its source when the answer is
 * a refusal of a type that fails, or a form sent back with what was wrong, which the page marks
 * ({@see FailedResponse}): a wrong password, a wrong one-time or recovery code, and a form with faults.
 * The count by source above asks those failures before the page runs, so past the class's number every
 * counted page from that source is answered over the limit, with the time to the minute's end, drawn as a
 * page. A page that is refused for a limit counts no failure, and drawing a page counts nothing. The
 * failures by address are one count with the token address's ({@see TokenEndpointLimiter}).
 *
 * A signed-in page that emails a link to the person's own sign-in address (a reauthentication's link, a
 * security reauthentication's link) is counted by the browser's sign-in session, which only that person's
 * signed-in browser can spend, and held to a day's number kept under the browser's mark and that address
 * ({@see LinkAddressLimits::overOwn()}): never by the address alone, which anyone who knows it could
 * spend from outside and so keep the owner from proving anything (SEC-63).
 *
 * The counts by target are made by {@see SignInLinkLimits}, which an operation that emails a link calls
 * as well, after the API layer has counted its source: this middleware hands it the page's count by source,
 * to be checked and counted with the minute's count by target in one step, so a call over either counts
 * neither.
 *
 * Declared on a route as `LimitSignInPage::class` alone, with the name of the field that holds the
 * address a link goes to (`LimitSignInPage::class.':address'`), or with {@see OWN_ADDRESS} for the
 * signed-in person's own sign-in address.
 */
final readonly class LimitSignInPage
{
    /** The declaration's word for the signed-in person's own sign-in address. */
    public const string OWN_ADDRESS = '@ownSignInAddress';

    /**
     * @param  SourceLimiter  $limiter  Counts the call against its source.
     * @param  SignIns  $signIns  The browser's sign-in, whose session a link to its own address is counted by.
     * @param  SignInLinkLimits  $linkLimits  The counts by target of a link, which an operation makes too.
     * @param  SignInAddressRepository  $signInAddresses  The signed-in person's own sign-in address.
     */
    public function __construct(
        private SourceLimiter $limiter,
        private SignIns $signIns,
        private SignInLinkLimits $linkLimits,
        private SignInAddressRepository $signInAddresses,
    ) {}

    /**
     * Count the call: by its source, and, for a page that emails a link, in the same step by the link's
     * targets ({@see SignInLinkLimits}); and once the page has answered, a failure where it failed.
     *
     * @param  Request  $request  The request, its connection read.
     * @param  Closure(Request): Response  $next  The page.
     * @param  string  $targetField  The field holding the address a link goes to, {@see OWN_ADDRESS}, or
     *                               empty for none.
     */
    public function handle(Request $request, Closure $next, string $targetField = ''): Response
    {
        $source = $this->limiter->countsFor(RateLimitClass::SignIn, $request);
        $counted = null;
        if ($targetField === self::OWN_ADDRESS) {
            $session = $this->signIns->current();
            $counted = $session === null
                ? $this->overSource($source)
                : $this->linkLimits->byOwnSession($request, $session, $this->signInAddresses->findForPerson($session->signedInPerson())?->value, $source);
        } else {
            $url = $targetField !== '' ? $request->input($targetField) : null;
            $counted = is_string($url) && trim($url) !== ''
                ? $this->linkLimits->byTarget($request, $url, $source)
                : $this->overSource($source);
        }

        if ($counted !== null) {
            return $counted;
        }
        FailedResponse::watch($request);
        $response = $next($request);
        if (FailedResponse::isMarked($request) || self::fails($response)) {
            $this->limiter->countFailure(RateLimitClass::SignIn, $request);
        }

        return $response;
    }

    /**
     * Whether a page's answer is a refusal of a type that fails: by its type where it is a refusal, and
     * otherwise by its status, which the pages' layer keeps when it draws the answer as a page
     * ({@see RespondAsPage}), so a page not found, or a form the framework refused, fails as the API's
     * refusal of that status does.
     *
     * @param  Response  $response  The page's answer.
     */
    private static function fails(Response $response): bool
    {
        if ($response instanceof RefusalResponse) {
            return $response->refusal->type()->isFailure();
        }
        foreach (RefusalType::cases() as $type) {
            if ($type->isFailure() && RefusalResponse::statusOf($type) === $response->getStatusCode()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Count the call by its source alone; null once it is counted.
     *
     * @param  list<array{0: CountedBy, 1: string, 2: int}>  $source  The counts by source.
     */
    private function overSource(array $source): ?RefusalResponse
    {
        $counted = $this->limiter->limitCounts(RateLimitClass::SignIn, $source);

        return $counted instanceof RefusalResponse ? $counted : null;
    }
}
