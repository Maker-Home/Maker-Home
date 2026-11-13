<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\CallerIdentifier;
use App\Enums\LogContextKey;
use App\Support\Api\RefusalResponse;
use App\Support\Refusal;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository as Context;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step one of an operation (docs/design.md SSO-14): who the caller is, asked of the one caller
 * identifier. A credential that is not good is refused here; no credential at all is nobody, whom the
 * permission step refuses when the operation is not public.
 */
final readonly class IdentifyCaller
{
    /**
     * @param  CallerIdentifier  $identifier  Reads the credentials.
     * @param  Context  $context  Laravel's Context, which names the actor on every log line.
     */
    public function __construct(
        private CallerIdentifier $identifier,
        private Context $context,
    ) {}

    /**
     * Identify the caller.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $caller = $this->identifier->identify($request);
        if ($caller instanceof Refusal) {
            return new RefusalResponse($caller);
        }
        $caller->keepOn($request);
        $this->context->add(LogContextKey::Actor->value, $caller->logName());

        return $next($request);
    }
}
