<?php

declare(strict_types=1);

namespace App\Http\Middleware\SignIn;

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
 * Who acts at the token address (docs/design.md AUD-1, AUD-4, API-14, API-15): the system, for the
 * client's call, with the request id and the connection's address. The address is not an operation, so
 * no caller is identified; what it can change in a record, ending a sign-in session whose code or
 * renewal value came back a second time, is recorded as the system's doing at that call.
 */
final readonly class ActAtTokenAddress
{
    /** What the trail says caused it. */
    public const string CAUSE = 'tokenAddress';

    /**
     * @param  ActorContext  $actors  Who is acting.
     * @param  Context  $context  Laravel's Context, which holds the request id.
     */
    public function __construct(
        private ActorContext $actors,
        private Context $context,
    ) {}

    /**
     * Run the token address as the system.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  Passport's token address.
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
