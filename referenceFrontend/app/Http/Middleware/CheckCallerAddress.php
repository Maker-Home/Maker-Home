<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\Api\CallerAddress;
use App\Support\Api\MalformedAddress;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\BadRequestHttpException;

/**
 * Refuses a request whose believed front header holds something that is not an address, before any
 * page acts on it or calls the API for it (docs/design.md SEC-54). The page is the 400 error page.
 */
final readonly class CheckCallerAddress
{
    /**
     * @param  CallerAddress  $addresses  The function for the person's address.
     */
    public function __construct(private CallerAddress $addresses) {}

    /**
     * Let the request through unless its address is malformed.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     *
     * @throws BadRequestHttpException When the front's header is not an address.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->addresses->of($request) instanceof MalformedAddress) {
            throw new BadRequestHttpException('The front\'s address header does not hold a network address.');
        }

        return $next($request);
    }
}
