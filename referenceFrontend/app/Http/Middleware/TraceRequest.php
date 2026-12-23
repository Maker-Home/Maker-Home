<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\RandomSource;
use App\Services\Api\RequestDeadline;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository;
use Symfony\Component\HttpFoundation\Response;

/**
 * Gives every request to the frontend an id of its own: in Laravel's context, so every log line carries
 * it, on every call to the API the request makes, and on the answer as `MH-Request-Id` (LOG-2).
 *
 * The id is the frontend's own: one a browser sends is not taken. It is the first step every request
 * passes, so it also starts the request's deadline, before the request waits for its session's lock.
 */
final readonly class TraceRequest
{
    /** The context key, and so the log field, of the request's id. */
    public const string CONTEXT_KEY = 'requestId';

    /** The header the id travels in, to the API and on the answer. */
    public const string HEADER = 'MH-Request-Id';

    /**
     * @param  RandomSource  $random  Where the id comes from.
     * @param  Repository  $context  Laravel's context.
     * @param  RequestDeadline  $deadline  The deadline of the request's calls to the server.
     */
    public function __construct(
        private RandomSource $random,
        private Repository $context,
        private RequestDeadline $deadline,
    ) {}

    /**
     * Give the request its id, and start its deadline.
     *
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $this->deadline->start();
        $requestId = bin2hex($this->random->bytes(16));
        $this->context->add(self::CONTEXT_KEY, $requestId);
        $response = $next($request);
        $response->headers->set(self::HEADER, $requestId);

        return $response;
    }
}
