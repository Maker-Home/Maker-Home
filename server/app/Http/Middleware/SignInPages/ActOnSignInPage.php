<?php

declare(strict_types=1);

namespace App\Http\Middleware\SignInPages;

use App\Contracts\ActorContext;
use App\Enums\ActorKind;
use App\Enums\ActorOrigin;
use App\Enums\CredentialKind;
use App\Enums\LogContextKey;
use App\Support\Api\AddressFacts;
use App\Support\Audit\Actor;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository as Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * Who acts on a sign-in page (docs/design.md AUD-1, AUD-4, API-13): the system, at that page, with the
 * request id and the connection's address. A sign-in page is not an operation and no credential comes
 * with it; what it writes (a sign-in session started or ended, a password set, a link made or used, a
 * proof given) is recorded as the system's doing at that page, each record naming the person it is
 * about.
 */
final readonly class ActOnSignInPage
{
    /** What the trail says caused it. */
    public const string CAUSE = 'signInPage';

    /**
     * @param  ActorContext  $actors  Who is acting.
     * @param  Context  $context  Laravel's Context, which holds the request id.
     */
    public function __construct(
        private ActorContext $actors,
        private Context $context,
    ) {}

    /**
     * Run the page as the system.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The page.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $requestId = $this->context->get(LogContextKey::RequestId->value);
        $actor = new Actor(
            ActorOrigin::Request,
            ActorKind::System,
            CredentialKind::None,
            is_string($requestId) ? $requestId : null,
            cause: self::CAUSE,
            connectionAddress: AddressFacts::of($request)->connectionAddress,
        );

        return $this->actors->actingAs($actor, static fn (): Response => $next($request));
    }
}
