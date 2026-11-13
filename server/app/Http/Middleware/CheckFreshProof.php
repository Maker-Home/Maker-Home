<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\FreshProofVerifier;
use App\Enums\Catalogue\FreshProof;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\RefusalResponse;
use App\Support\Api\ResolvedPath;
use App\Support\Api\StandardRefusals;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step ten, and one of the four declarations (docs/design.md SEC-59, API-10, R64): whether the operation
 * asks for a fresh proof, `none`, `each` time or `recent`. The sign-in part's records answer whether a
 * proof that counts is there. It comes after the input step and after a repeat with a kept answer has
 * been answered, so a repeat is answered and not refused, and a proof given for `each` is named only for
 * a call that is otherwise good; that call claims it at the start of its transaction
 * ({@see WrapInTransaction}).
 *
 * Declared on a route as `CheckFreshProof::using(FreshProof::Each)`.
 */
final readonly class CheckFreshProof
{
    /**
     * @param  FreshProofVerifier  $proofs  The records of proofs.
     * @param  OperationDeclarations  $operations  Names the operation.
     */
    public function __construct(
        private FreshProofVerifier $proofs,
        private OperationDeclarations $operations,
    ) {}

    /**
     * The declaration of the fresh proof a route asks for.
     *
     * @param  FreshProof  $proof  What it asks for.
     */
    public static function using(FreshProof $proof): string
    {
        return self::class.':'.$proof->value;
    }

    /**
     * Refuse a call that lacks the proof asked for.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     * @param  string  $proof  The declared value.
     */
    public function handle(Request $request, Closure $next, string $proof): Response
    {
        $asked = FreshProof::from($proof);
        $route = $request->route();
        if ($asked !== FreshProof::None && $route instanceof Route
            && ! $this->proofs->hasProof(Caller::of($request), $asked, (string) $this->operations->operationId($route), ResolvedPath::of($request)->ids)) {
            return new RefusalResponse(StandardRefusals::freshProofNeeded());
        }

        return $next($request);
    }
}
