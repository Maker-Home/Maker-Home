<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\PermissionAnswer;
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
 * Step seven of an operation (docs/design.md SEC-10, PRM-15): the permission for each record the path
 * named, asked of the one permission function. A record that is not the caller's is answered exactly as
 * one that does not exist, so nobody can count records by the answers. A public operation asks nothing.
 */
final readonly class CheckRecordPermission
{
    /**
     * @param  PermissionAnswer  $permissions  The permission function.
     * @param  OperationDeclarations  $operations  Reads the permission the operation declares.
     */
    public function __construct(
        private PermissionAnswer $permissions,
        private OperationDeclarations $operations,
    ) {}

    /**
     * Refuse a record the caller may not reach, as not found.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $permission = $route instanceof Route ? $this->operations->read($route)->permission : null;
        if ($permission !== null) {
            $caller = Caller::of($request);
            foreach (ResolvedPath::of($request)->records as $record) {
                if (! $this->permissions->forRecord($caller, $permission, $record)) {
                    return new RefusalResponse(StandardRefusals::notFound());
                }
            }
        }

        return $next($request);
    }
}
