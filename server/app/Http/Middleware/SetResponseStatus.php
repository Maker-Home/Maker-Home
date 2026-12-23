<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The status of a successful answer where it is not 200 with a body or 204 without (API-1): 201 for
 * something made, 202 for something taken to be done later. A refusal's status is left alone.
 */
final readonly class SetResponseStatus
{
    /**
     * The declaration of a route's answer status, `SetResponseStatus::using(201)`.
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
     * @param  Closure(Request): Response  $next  The operation.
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
