<?php

declare(strict_types=1);

namespace App\Http\Middleware\SignInPages;

use App\Contracts\ActorContext;
use App\Enums\ActorOrigin;
use App\Enums\ActorType;
use App\Enums\CredentialType;
use App\Enums\LogContextKey;
use App\Services\SignInPages\SignIns;
use App\Support\Api\AddressDetails;
use App\Support\Audit\Actor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository as Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who acts on a sign-in page (docs/design.md AUD-1, AUD-3, AUD-4, API-13), with the request id and the
 * connection's address.
 *
 * On a page a signed-in person uses as themselves (the security pages, signing out, giving a reauthentication
 * by password or by its emailed link and the step for either, the step before a change, the step where
 * the second factor is given again, and pressing a security reauthentication's link), where the browser is signed in to a
 * live sign-in session, the person of that session acts, naming it: a password changed, an address
 * change asked, a sign-out or a reauthentication given is theirs in the trail. Everywhere else, where nobody has
 * signed in yet or a link is acting for its person, the system acts at that page, each record naming the
 * person it is about. A sign-in page is not an operation, and no credential comes with it.
 */
final readonly class ActOnSignInPage
{
    /** What the trail says caused it. */
    public const string CAUSE = 'signInPage';

    /** The pages a signed-in person uses as themselves. */
    private const array PERSON_PAGES = ['signIn/security', 'signIn/security/*', 'signIn/signOut', 'signIn/reauthentication/*', 'signIn/reauthenticationLink', 'signIn/securityLink', 'signIn/secondFactor/reauthentication/*', 'signIn/secondFactor/change', 'signIn/secondFactor/change/*', 'signIn/secondFactor/again', 'signIn/secondFactor/again/*'];

    /**
     * @param  ActorContext  $actors  Who is acting.
     * @param  Context  $context  Laravel's Context, which holds the request id.
     * @param  SignIns  $signIns  The browser's sign-in session.
     */
    public function __construct(
        private ActorContext $actors,
        private Context $context,
        private SignIns $signIns,
    ) {}

    /**
     * Run the page as the person signed in on it, or as the system.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The page.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $requestId = $this->context->get(LogContextKey::RequestId->value);
        $session = $request->is(...self::PERSON_PAGES) ? $this->signIns->current() : null;
        $actor = new Actor(
            ActorOrigin::Request,
            $session === null ? ActorType::System : ActorType::Person,
            CredentialType::None,
            is_string($requestId) ? $requestId : null,
            personId: $session?->signedInPerson()->public_id,
            cause: self::CAUSE,
            connectionAddress: AddressDetails::of($request)->connectionAddress,
            signInSessionId: $session?->public_id,
        );

        return $this->actors->actingAs($actor, static fn (): Response => $next($request));
    }
}
