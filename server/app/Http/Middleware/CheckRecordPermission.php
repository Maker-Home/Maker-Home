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
 *
 * A path that names no record gives a relationship nothing to reach, so where the operation's permission
 * is one a relationship could give, the caller must hold it for every record, and is otherwise refused as
 * not permitted, as the step for the operation refuses. An operation on the caller's own records alone
 * declares so ({@see CheckPermission::ownRecords()}) and is not asked.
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
        $declared = $route instanceof Route ? $this->operations->read($route) : null;
        $permission = $declared?->permission;
        if ($declared !== null && $permission !== null) {
            $caller = Caller::of($request);
            $records = ResolvedPath::of($request)->records;
            if ($records === [] && $declared->asksForEveryRecord() && ! $this->permissions->holdsForEveryRecord($caller, $permission)) {
                return new RefusalResponse(StandardRefusals::permissionMissing($permission));
            }
            foreach ($records as $record) {
                if (! $this->permissions->forRecord($caller, $permission, $record)) {
                    return new RefusalResponse(StandardRefusals::notFound());
                }
            }
        }

        return $next($request);
    }
}
