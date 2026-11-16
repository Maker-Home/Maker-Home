<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Enums\Catalogue\TokenScope;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step four, and one of the four declarations (docs/design.md API-24, API-10): the scopes of token that
 * include the operation. A token must carry one of them, whether it names a person or, as a link's may,
 * only an address (R56). A public operation consults no scope and lists none, and a call made with a key
 * alone consults none.
 *
 * Declared on a route as `CheckScope::using(TokenScope::Everything, TokenScope::PersonalToken)`, or
 * `CheckScope::none()` for a public operation.
 */
final readonly class CheckScope
{
    /**
     * The declaration of a route's scopes.
     *
     * @param  TokenScope  ...$scopes  The scopes that include the operation.
     */
    public static function using(TokenScope ...$scopes): string
    {
        return self::class.':'.implode(',', array_map(static fn (TokenScope $scope): string => $scope->value, $scopes));
    }

    /**
     * The declaration of a public operation, which lists no scope.
     */
    public static function none(): string
    {
        return self::class;
    }

    /**
     * Refuse a token whose scopes do not include the operation.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     * @param  string  ...$scopes  The declared scopes' values.
     */
    public function handle(Request $request, Closure $next, string ...$scopes): Response
    {
        $declared = array_values(array_map(static fn (string $scope): TokenScope => TokenScope::from($scope), array_filter($scopes, static fn (string $scope): bool => $scope !== '')));
        if (! self::admits(Caller::of($request), $declared)) {
            return new RefusalResponse(StandardRefusals::scopeExcludes());
        }

        return $next($request);
    }

    /**
     * Whether a caller's credential reaches what these scopes include: a person's token that holds one
     * of them, and any caller with no token, whom no scope consults. No scope declared shuts no one out.
     *
     * @param  Caller  $caller  Who is calling.
     * @param  list<TokenScope>  $scopes  The scopes that include it.
     */
    public static function admits(Caller $caller, array $scopes): bool
    {
        return $scopes === [] || ! $caller->hasToken() || array_intersect(
            array_map(static fn (TokenScope $scope): string => $scope->value, $caller->scopes),
            array_map(static fn (TokenScope $scope): string => $scope->value, $scopes),
        ) !== [];
    }
}
