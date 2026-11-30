<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Api\InputRecords;
use App\Support\Api\RefusalResponse;
use App\Support\Database\TransactionTry;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * The step that ends refused a call whose input names, by a field the step that resolves the input's ids only looks
 * for, an id of none (docs/design.md SEC-10, API-1; docs/codingStandards.md, the order of steps). The operation runs
 * first, inside its transaction ({@see WrapInTransaction}): it takes that field's record where it takes it
 * ({@see InputRecords::one()}), finds none there, and refuses it as it refuses a record of it the caller may not use,
 * so every refusal it gives before it takes the record (who the caller is, what the request asks, the state of
 * the path's record) answers an id of none as it answers a real record, and the two are answered alike
 * ({@see ResolveInputIds}).
 *
 * An operation that answers success all the same, having never taken the record it named, is answered the held
 * refusal in its place, and the transaction is rolled back, since its answer is no longer a success: nothing it wrote
 * is kept, and the job it queued and the hook it announced are rows of that transaction. While the operation runs
 * it may call no plugin and may not commit before a call out ({@see TransactionTry::holdCallsOut()}), so nothing
 * leaves the server. An operation that keeps its own transactions has none to roll back, and is answered the
 * refusal before it runs.
 */
final readonly class AnswerUnknownInputIds
{
    /**
     * @param  TransactionTry  $tries  The try open now, told while an id of none is held, so no call out is made.
     */
    public function __construct(private TransactionTry $tries) {}

    /**
     * Run the operation, and answer the id of none held where it answered success.
     *
     * @param  Request  $request  The request, inside its transaction.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $unknown = InputRecords::of($request)->unknown;
        if ($unknown === null) {
            return $next($request);
        }
        $route = $request->route();
        if ($route instanceof Route && KeepsOwnTransactions::isDeclaredOn($route)) {
            return new RefusalResponse($unknown);
        }
        $this->tries->holdCallsOut(true);
        try {
            $response = $next($request);
        } finally {
            $this->tries->holdCallsOut(false);
        }

        return $response->isSuccessful() ? new RefusalResponse($unknown) : $response;
    }
}
