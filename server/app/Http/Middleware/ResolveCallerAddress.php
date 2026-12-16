<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\CallerAddress;
use App\Contracts\SignIn\FrontendOrigins;
use App\Enums\LogContextKey;
use App\Support\Api\AddressDetails;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\FirstParty\FirstPartyCall;
use App\Support\PublicId;
use App\Support\Refusal;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository as Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step two of an operation (docs/design.md SEC-54): the caller's address, now that the caller is known,
 * so that an address stated by a frontend's key can be believed. Asked of the one caller-address
 * function; the facts replace the connection's on the request and in Laravel's Context.
 *
 * The same key's word is taken for one more fact (LOG-2): the id the frontend gave its own request, sent
 * in `MH-Request-Id`, is kept in the Context as a log field beside the server's own id, so one click is
 * followed from the frontend's log into the server's. It is believed only where the stated address is,
 * from a frontend's key, only in the shape of an id, and it replaces nothing: the server's id is still
 * the one every log line, job, hook and audit entry carries.
 *
 * And one more (API-13): the origin a frontend states for itself in `MH-Frontend-Origin`, on any call
 * through its key, is kept beside the key only where it is exactly the origin of one of the return
 * addresses of the client that live marked key names. One that fails is dropped, and a link the call
 * causes lands on that client's home instead.
 */
final readonly class ResolveCallerAddress
{
    /** The shape of a request id a frontend may state: letters and digits, from the length of the server's own ids to 64, so a frontend's own longer id is taken. */
    private const string REQUEST_ID_PATTERN = '/^[A-Za-z0-9]{'.PublicId::LENGTH.',64}$/';

    /**
     * @param  CallerAddress  $addresses  The caller-address function.
     * @param  Context  $context  Laravel's Context.
     * @param  FrontendOrigins  $frontends  Checks the origin a frontend states.
     */
    public function __construct(
        private CallerAddress $addresses,
        private Context $context,
        private FrontendOrigins $frontends,
    ) {}

    /**
     * Resolve the caller's address.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $details = $this->addresses->getCallerAddress($request, AddressDetails::of($request), Caller::of($request));
        if ($details instanceof Refusal) {
            return new RefusalResponse($details);
        }
        $origin = $request->headers->get(FirstPartyCall::ORIGIN_HEADER);
        if ($details->frontendKeyId !== null && is_string($origin) && $origin !== '') {
            $details = $details->withFrontendOrigin($this->frontends->findStatedOrigin($details->frontendKeyId->value, $origin));
        }
        $details->keepOn($request);
        $this->context->add(LogContextKey::StatedAddress->value, $details->statedAddress);
        $this->context->add(LogContextKey::AddressVouchedBy->value, $details->vouchedBy->value);
        $this->context->add(LogContextKey::VouchingIntegrationKeyId->value, $details->vouchingIntegrationKeyId?->value);
        $stated = $request->headers->get(TraceRequest::HEADER);
        if ($details->vouchingIntegrationKeyId !== null && is_string($stated) && preg_match(self::REQUEST_ID_PATTERN, $stated) === 1) {
            $this->context->add(LogContextKey::FrontendRequestId->value, $stated);
        }

        return $next($request);
    }
}
