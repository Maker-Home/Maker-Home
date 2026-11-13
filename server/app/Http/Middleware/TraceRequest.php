<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\LogContextKey;
use App\Support\Api\OperationDeclarations;
use App\Support\PublicIdGenerator;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Log\Context\Repository as Context;
use Illuminate\Routing\Route;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Response;

/**
 * The first step of every request (docs/design.md LOG-1, LOG-2): it gives the request its id, puts the
 * id into Laravel's Context, so every log line and every job the request leads to carries it, and
 * writes it on the answer as `MH-Request-Id`. Being the outermost step, it is also the last to see the
 * answer, and writes the request's log line: the operation, the method, the status and how long it
 * took. Never the query string, and never the path's values: a route is named by its template.
 */
final readonly class TraceRequest
{
    /** The header the request id leaves in. */
    public const string HEADER = 'MH-Request-Id';

    /**
     * @param  PublicIdGenerator  $ids  Makes the request id.
     * @param  Context  $context  Laravel's Context.
     * @param  OperationDeclarations  $operations  Names the operation the request reached.
     * @param  LoggerInterface  $log  The log.
     */
    public function __construct(
        private PublicIdGenerator $ids,
        private Context $context,
        private OperationDeclarations $operations,
        private LoggerInterface $log,
    ) {}

    /**
     * Trace one request.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $requestId = $this->ids->next()->value;
        $this->context->add(LogContextKey::RequestId->value, $requestId);
        $started = hrtime(true);

        $response = $next($request);

        $response->headers->set(self::HEADER, $requestId);
        $route = $request->route();
        $isOperation = $route instanceof Route && $this->operations->isOperation($route);
        $this->log->info('Request answered', [
            'operationId' => $isOperation ? $this->operations->operationId($route) : null,
            'route' => $route instanceof Route ? $route->uri() : null,
            'method' => $request->getMethod(),
            'status' => $response->getStatusCode(),
            'durationMs' => intdiv(hrtime(true) - $started, 1_000_000),
        ]);

        return $response;
    }
}
