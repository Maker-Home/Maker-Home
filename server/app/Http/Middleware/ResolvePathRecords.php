<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\RateLimits\RefusedPermissions;
use App\Support\Api\Caller;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PathRecords;
use App\Support\Api\RefusalResponse;
use App\Support\Api\ResolvedPath;
use App\Support\Api\StandardRefusals;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step six of an operation (docs/design.md SEC-10): each id in the path resolved to its record, in path
 * order, by the resolver its part registered. An unknown id is not found. The record takes the
 * parameter's place, so the controller is given the record and never the id.
 *
 * An unknown id is counted as a security event against the caller of an operation that is not public,
 * as the step for records counts a record the caller may not reach (SEC-28): so a hidden record and an
 * id that names nothing leave the same count, and nobody tells them apart by what their tries raise, and
 * a scan of made-up ids is counted too. A public operation counts neither.
 */
final readonly class ResolvePathRecords
{
    /**
     * @param  PathRecords  $resolvers  The resolver of each path parameter.
     * @param  OperationDeclarations  $operations  Says whether the operation is public.
     * @param  RefusedPermissions  $refusals  Counts an unknown id as a security event.
     */
    public function __construct(
        private PathRecords $resolvers,
        private OperationDeclarations $operations,
        private RefusedPermissions $refusals,
    ) {}

    /**
     * Resolve the path's records.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     *
     * @throws \LogicException When a path parameter has no resolver: the operation is not whole.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $records = [];
        $ids = [];
        if ($route instanceof Route) {
            foreach ($route->parameterNames() as $name) {
                $value = $route->parameter($name);
                $record = is_string($value) ? $this->resolvers->resolverFor($name)->resolve($value, $records) : null;
                if ($record === null) {
                    if (! $this->operations->read($route)->isPublic()) {
                        $this->refusals->refusedPermission(Caller::of($request)->logName());
                    }

                    return new RefusalResponse(StandardRefusals::notFound());
                }
                $records[$name] = $record;
                $ids[] = (string) $value;
                $route->setParameter($name, $record);
            }
        }
        (new ResolvedPath($records, $ids))->keepOn($request);

        return $next($request);
    }
}
