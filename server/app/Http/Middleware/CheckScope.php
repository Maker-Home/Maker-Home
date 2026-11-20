<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\Permissions\StudentReach;
use App\Enums\Catalogue\TokenScope;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Api\TokenChoice;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step four, and one of the four declarations (docs/design.md API-24, API-10): the scopes of token that
 * include the operation. A token must carry one of them, whether it names a person or, as a link's may,
 * only an address (R56). A public operation consults no scope and lists none, and a call made with a key
 * alone consults none.
 *
 * A personal token its person narrowed as they made it (API-18) carries entries of that choice and not
 * everything. An operation that takes everything is open to it where its choice includes the operation's
 * permission's area, for reading or changing, with the admin work where only a role gives the permission
 * ({@see TokenChoice}): the declaration is read only for such a token, so a token of everything costs
 * nothing more. Only the operations that read and end the token in use declare every entry, so any token
 * can see and end what it holds: `CheckScope::everyPersonalToken()`.
 *
 * Declared on a route as `CheckScope::using(TokenScope::Everything, TokenScope::PayLink)`, or
 * `CheckScope::none()` for a public operation.
 */
final readonly class CheckScope
{
    /**
     * @param  OperationDeclarations  $operations  Reads what the operation declares, for a narrowed token.
     * @param  StudentReach  $students  Whether the token's person has students, for a permission the relationship `student` gives.
     */
    public function __construct(private OperationDeclarations $operations, private StudentReach $students) {}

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
     * The declaration of an operation open to every personal token whatever its choice, as to a token of
     * everything: reading and ending the token in use.
     */
    public static function everyPersonalToken(): string
    {
        return self::using(TokenScope::Everything, ...array_values(array_filter(TokenScope::cases(), static fn (TokenScope $scope): bool => $scope->isChoice())));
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
        $caller = Caller::of($request);
        if (self::admits($caller, $declared)) {
            return $next($request);
        }
        $route = $request->route();
        if (TokenChoice::isNarrowed($caller) && $route instanceof Route) {
            $operation = $this->operations->read($route);
            if (TokenChoice::decides($operation) && $operation->permission !== null) {
                $changes = $operation->method !== 'GET';
                $refusal = TokenChoice::refusal($caller, $operation->permission, $changes);
                // A person with students reaches them without the admin work, and their own students alone.
                if ($refusal !== null && TokenChoice::givenToStudents($operation->permission) && $this->students->studentsOf($caller) !== null) {
                    $refusal = TokenChoice::refusal($caller, $operation->permission, $changes, true);
                }

                return $refusal === null ? $next($request) : new RefusalResponse($refusal);
            }
        }

        return new RefusalResponse(StandardRefusals::scopeExcludes());
    }

    /**
     * Whether a caller's credential reaches what these scopes include: a person's token that holds one
     * of them, and any caller with no token, whom no scope consults. No scope declared shuts no one out.
     * A service asks {@see TokenChoice::admits()}, which reads a narrowed token's choice too, and never this.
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
