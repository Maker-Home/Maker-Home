<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Declared by an operation whose success is not 200 with a body or 204 without (docs/design.md API-1):
 * 201 for something made, 202 for something taken to be done later. It sets the status of a successful
 * answer and leaves a refusal's alone.
 *
 * Declared on a route as `SetResponseStatus::using(201)`.
 */
final readonly class SetResponseStatus
{
    /**
     * The declaration of a route's answer status.
     *
     * @param  int  $status  201, 202 or 204.
     */
    public static function using(int $status): string
    {
        return self::class.':'.$status;
    }

    /**
     * Give a success its declared status.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The operation.
     * @param  string  $status  The declared status.
     */
    public function handle(Request $request, Closure $next, string $status): Response
    {
        $response = $next($request);
        if ($response->isSuccessful()) {
            $response->setStatusCode((int) $status);
        }

        return $response;
    }
}
