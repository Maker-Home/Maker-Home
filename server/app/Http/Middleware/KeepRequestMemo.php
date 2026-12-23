<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Api\RequestMemo;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * What the steps of a read read is kept for the request, so a fact is read once (P6).
 *
 * The memo ({@see RequestMemo}) is open only for a request with a safe method, from before any other
 * step of the operation until the answer has been written. For any other method nothing is kept at all,
 * so a write, its locks and what it reads under them are never answered from before.
 */
final readonly class KeepRequestMemo
{
    /**
     * @param  RequestMemo  $memo  The request's memo.
     */
    public function __construct(private RequestMemo $memo) {}

    /**
     * Keep what is read while the operation is answered, when it only reads.
     *
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->isMethodSafe()) {
            return $next($request);
        }
        $this->memo->begin();
        try {
            return $next($request);
        } finally {
            $this->memo->end();
        }
    }
}
