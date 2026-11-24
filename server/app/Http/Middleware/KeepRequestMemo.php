<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Api\RequestMemo;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The first step of an operation (P6): for an operation that only reads, called with a safe method, what
 * its steps read is kept for the request ({@see RequestMemo}), so a fact asked by the caller's
 * identification, the permission function and the answer is read once. The memo is emptied when the
 * answer has been written, and for any other method nothing is kept at all, so a write, its locks and
 * what it reads under them are never answered from before.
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
     * @param  Request  $request  The request.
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
