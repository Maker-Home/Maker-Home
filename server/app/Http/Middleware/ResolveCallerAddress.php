<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\CallerAddress;
use App\Enums\LogContextKey;
use App\Support\Api\AddressFacts;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository as Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step two of an operation (docs/design.md SEC-54): the caller's address, now that the caller is known,
 * so that an address stated by a frontend's key can be believed. Asked of the one caller-address
 * function; the facts replace the connection's on the request and in Laravel's Context.
 */
final readonly class ResolveCallerAddress
{
    /**
     * @param  CallerAddress  $addresses  The caller-address function.
     * @param  Context  $context  Laravel's Context.
     */
    public function __construct(
        private CallerAddress $addresses,
        private Context $context,
    ) {}

    /**
     * Resolve the caller's address.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $facts = $this->addresses->ofCaller($request, AddressFacts::of($request), Caller::of($request));
        if ($facts instanceof Refusal) {
            return new RefusalResponse($facts);
        }
        $facts->keepOn($request);
        $this->context->add(LogContextKey::StatedAddress->value, $facts->statedAddress);
        $this->context->add(LogContextKey::AddressVouchedBy->value, $facts->vouchedBy->value);
        $this->context->add(LogContextKey::VouchingIntegrationKeyId->value, $facts->vouchingIntegrationKeyId?->value);

        return $next($request);
    }
}
