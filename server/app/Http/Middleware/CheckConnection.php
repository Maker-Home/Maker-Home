<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\CallerAddress;
use App\Enums\LogContextKey;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository as Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * The last of the steps every request takes (docs/design.md SEC-54): the listener and the connection's
 * address, read by the one caller-address function, which refuses a blocked address. The facts are kept
 * on the request and in Laravel's Context.
 */
final readonly class CheckConnection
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
     * Read the connection.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $details = $this->addresses->getConnectionAddress($request);
        if ($details instanceof Refusal) {
            return new RefusalResponse($details);
        }
        $details->keepOn($request);
        $this->context->add(LogContextKey::ConnectionAddress->value, $details->connectionAddress);
        $this->context->add(LogContextKey::StatedAddress->value, $details->statedAddress);
        $this->context->add(LogContextKey::AddressVouchedBy->value, $details->vouchedBy->value);

        return $next($request);
    }
}
