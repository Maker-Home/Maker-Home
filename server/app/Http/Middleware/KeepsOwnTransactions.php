<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use Closure;
use Illuminate\Database\ConnectionResolverInterface;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * The declaration that an operation keeps its own transactions (docs/design.md API-10, R97, SEC-20): an
 * operation that checks a secret counts the guess before it checks it, outside any transaction, as a
 * count that must hold is written, and then opens its own. So the layer opens none for it: the
 * transaction step ({@see WrapInTransaction}) sets the actor and runs the operation as it is.
 *
 * As a step it holds the layer to that: it throws where a transaction is open when the operation is
 * reached, which only a step out of order could have opened. Only a first-party operation that asks no
 * reauthentication and takes no idempotency key may declare it, since the layer's one transaction is where a
 * reauthentication is claimed and a first answer kept; the route walk holds that.
 *
 * Declared on a route as `KeepsOwnTransactions::class`.
 */
final readonly class KeepsOwnTransactions
{
    /**
     * @param  ConnectionResolverInterface  $connections  The database whose transaction must not be open. Its default connection is asked at each call.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

    /**
     * Whether a route declares that its operation keeps its own transactions.
     *
     * @param  Route  $route  The route.
     */
    public static function isDeclaredOn(Route $route): bool
    {
        return in_array(self::class, $route->middleware(), true);
    }

    /**
     * Run the operation with no transaction open.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The operation.
     *
     * @throws \LogicException When a transaction is open: a step is out of order.
     */
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->connections->connection()->transactionLevel() > 0) {
            throw new \LogicException('An operation that keeps its own transactions is reached with one open.');
        }

        return $next($request);
    }
}
