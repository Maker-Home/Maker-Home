<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\NamedLock;
use App\Services\Api\IdempotencyKeyStore;
use App\Support\Api\Caller;
use App\Support\Api\IdempotencyClaim;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step nine, declared by an operation that takes one (docs/design.md API-4, R64): an `Idempotency-Key`,
 * and a repeat of the call with the same key answered with the first answer. It runs ahead of the fresh
 * proof, so a repeat of a call that asked for a proof each time is answered with the first answer and
 * not refused for a proof already used.
 *
 * A key is the caller's own: two callers never share one. A repeat must be the same request (method,
 * path, query and body), or it is refused. Two uses of one key at once wait for each other on a named
 * lock, so the operation runs once. The first successful answer is kept inside the operation's own
 * transaction ({@see WrapInTransaction}), so it is kept exactly when the change is; a refusal changes
 * nothing and is not kept, so a repeat of a refused call is tried afresh. Without the header the call is
 * an ordinary one.
 *
 * Declared on a route as `KeepIdempotency::class`.
 */
final readonly class KeepIdempotency
{
    /** The header. */
    public const string HEADER = 'Idempotency-Key';

    /** What a key is: 16 to 128 printable ASCII characters, no space among them. */
    public const string KEY_PATTERN = '^[\x21-\x7E]{16,128}$';

    /** How long a second use of a key waits for the first to finish, in seconds. */
    private const float LOCK_WAIT_SECONDS = 10.0;

    /**
     * @param  IdempotencyKeyStore  $store  The kept answers.
     * @param  NamedLock  $locks  The named locks.
     * @param  OperationDeclarations  $operations  Names the operation.
     */
    public function __construct(
        private IdempotencyKeyStore $store,
        private NamedLock $locks,
        private OperationDeclarations $operations,
    ) {}

    /**
     * Answer a repeat with the first answer.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $key = $request->headers->get(self::HEADER);
        $route = $request->route();
        if ($key === null || ! $route instanceof Route) {
            return $next($request);
        }
        if (preg_match('/'.self::KEY_PATTERN.'/', $key) !== 1) {
            return new RefusalResponse(StandardRefusals::malformed([self::HEADER => 'An idempotency key is 16 to 128 printable characters.']));
        }
        $claim = new IdempotencyClaim(
            Caller::of($request)->logName(),
            (string) $this->operations->operationId($route),
            $key,
            hash('sha256', implode("\n", [$request->getMethod(), $request->getPathInfo(), (string) $request->getQueryString(), $request->getContent()])),
        );
        if (! $this->locks->takeForSession($claim->lockName(), self::LOCK_WAIT_SECONDS)) {
            return new RefusalResponse(StandardRefusals::idempotencyKeyInFlight());
        }
        try {
            $first = $this->store->find($claim);
            if ($first !== null) {
                return $first->requestFingerprint === $claim->requestFingerprint
                    ? $first->response()
                    : new RefusalResponse(StandardRefusals::idempotencyKeyReused());
            }
            $claim->keepOn($request);

            return $next($request);
        } finally {
            $this->locks->releaseSession($claim->lockName());
        }
    }
}
