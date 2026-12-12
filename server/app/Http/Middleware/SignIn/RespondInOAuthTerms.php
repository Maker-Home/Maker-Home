<?php

declare(strict_types=1);

namespace App\Http\Middleware\SignIn;

use App\Enums\Catalogue\RefusalCode;
use App\Support\Api\RefusalResponse;
use Closure;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response as LaravelResponse;
use Symfony\Component\HttpFoundation\Response;

/**
 * The token address answers every refusal in OAuth's own terms (docs/design.md API-14, RFC 6749 section
 * 5.2), as Passport does for its own: `error` and `error_description`, and never this API's envelope,
 * which a client of OAuth does not read. A refusal made by the project's own steps in front of Passport,
 * the rate limit of the class `signIn` above all, is written again in those terms with its status and its
 * headers kept, so a caller over the limit is answered 429 with `Retry-After` and the error `slow_down`,
 * and a frontend's key that is not live is answered 401 with the error `invalid_client`.
 * A failure thrown behind it, which Laravel has already logged and drawn as its own page, is answered
 * `server_error` with status 500, saying nothing of what went wrong. A browser that waited out the lock
 * on its session at the authorization address is no failure: the page that says to try again, which
 * carries the lock's exception, leaves as it is (R128).
 *
 * It is the first of the layer's global steps, so it sees every answer that leaves either OAuth address,
 * a refusal by a global step (a blocked address, a request too large, the time limit) included; for any
 * other address it does nothing.
 */
final readonly class RespondInOAuthTerms
{
    /** The two OAuth addresses, as the request's path is matched. */
    public const array ADDRESSES = ['oauth/token', 'oauth/authorize'];

    /**
     * Write a refusal of the steps behind it, or a failure thrown behind it, as OAuth's.
     *
     * @param  Request  $request  The request to the token address.
     * @param  Closure(Request): Response  $next  The rate limit, and Passport's token address.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        if (! $request->is(...self::ADDRESSES)) {
            return $response;
        }
        if (($response instanceof JsonResponse || $response instanceof LaravelResponse) && $response->exception !== null && ! $response->exception instanceof LockTimeoutException) {
            return new JsonResponse(['error' => 'server_error', 'error_description' => 'The server failed unexpectedly.'], 500, ['Cache-Control' => 'no-store']);
        }
        if (! $response instanceof RefusalResponse) {
            return $response;
        }
        $answer = new JsonResponse(
            ['error' => self::errorOf($response->refusal->code), 'error_description' => $response->refusal->devMessage],
            $response->getStatusCode(),
        );
        foreach (['Retry-After', 'Cache-Control'] as $header) {
            if ($response->headers->has($header)) {
                $answer->headers->set($header, (string) $response->headers->get($header));
            }
        }

        return $answer;
    }

    /**
     * OAuth's error code for one of this API's refusals.
     *
     * @param  RefusalCode  $code  The refusal's code.
     */
    private static function errorOf(RefusalCode $code): string
    {
        return match ($code) {
            RefusalCode::OverLimit => 'slow_down',
            RefusalCode::NoCredential => 'invalid_client',
            RefusalCode::Unavailable => 'temporarily_unavailable',
            RefusalCode::Unexpected => 'server_error',
            default => 'invalid_request',
        };
    }
}
