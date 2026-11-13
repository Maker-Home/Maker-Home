<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\PermissionAnswer;
use App\Enums\Catalogue\Permission;
use App\Support\Api\Caller;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Refusal;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step five, and one of the four declarations (docs/design.md SEC-1, API-10, PRM-11): the permission the
 * operation requires, or that it is public. A call with no credential to an operation that is not
 * public is refused for its missing credential; any other caller is asked of the one permission
 * function, before any record is looked at.
 *
 * Declared on a route as `CheckPermission::using(Permission::MembersPersonView)`, or
 * `CheckPermission::public()`.
 */
final readonly class CheckPermission
{
    /** The declaration's value for a public operation. */
    public const string PUBLIC = 'public';

    /**
     * @param  PermissionAnswer  $permissions  The permission function.
     */
    public function __construct(private PermissionAnswer $permissions) {}

    /**
     * The declaration of the permission a route requires.
     *
     * @param  Permission  $permission  The permission.
     */
    public static function using(Permission $permission): string
    {
        return self::class.':'.$permission->value;
    }

    /**
     * The declaration of a public operation.
     */
    public static function public(): string
    {
        return self::class.':'.self::PUBLIC;
    }

    /**
     * Refuse a caller who may not use the operation.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     * @param  string  $permission  The permission's key, or `public`.
     */
    public function handle(Request $request, Closure $next, string $permission): Response
    {
        if ($permission === self::PUBLIC) {
            return $next($request);
        }
        $caller = Caller::of($request);
        if ($caller->isNobody()) {
            return new RefusalResponse(StandardRefusals::noCredential());
        }
        $answer = $this->permissions->forOperation($caller, Permission::from($permission));
        if ($answer instanceof Refusal) {
            return new RefusalResponse($answer);
        }

        return $next($request);
    }
}
