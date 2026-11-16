<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\ReauthenticationVerifier;
use App\Enums\Catalogue\Reauthentication;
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
 * asks for a reauthentication, `none`, `each` time or `recent`. The sign-in part's records answer whether a
 * reauthentication that counts is there. It comes after the input step and after a repeat with a kept answer has
 * been answered, so a repeat is answered and not refused, and a reauthentication given for `each` is named only for
 * a call that is otherwise good; that call claims it at the start of its transaction
 * ({@see WrapInTransaction}).
 *
 * Declared on a route as `CheckReauthentication::using(Reauthentication::Each)`.
 */
final readonly class CheckReauthentication
{
    /**
     * @param  ReauthenticationVerifier  $reauthentications  The records of reauthentications.
     * @param  OperationDeclarations  $operations  Names the operation.
     */
    public function __construct(
        private ReauthenticationVerifier $reauthentications,
        private OperationDeclarations $operations,
    ) {}

    /**
     * The declaration of the reauthentication a route asks for.
     *
     * @param  Reauthentication  $reauthentication  What it asks for.
     */
    public static function using(Reauthentication $reauthentication): string
    {
        return self::class.':'.$reauthentication->value;
    }

    /**
     * Refuse a call that lacks the reauthentication asked for.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     * @param  string  $reauthentication  The declared value.
     */
    public function handle(Request $request, Closure $next, string $reauthentication): Response
    {
        $asked = Reauthentication::from($reauthentication);
        $route = $request->route();
        if ($asked !== Reauthentication::None && $route instanceof Route
            && ! $this->reauthentications->hasReauthentication(Caller::of($request), $asked, (string) $this->operations->operationId($route), ResolvedPath::of($request)->ids)) {
            return new RefusalResponse(StandardRefusals::reauthenticationNeeded());
        }

        return $next($request);
    }
}
