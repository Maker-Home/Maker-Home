<?php

declare(strict_types=1);

namespace App\Http\Middleware;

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
 */
final readonly class ResolvePathRecords
{
    /**
     * @param  PathRecords  $resolvers  The resolver of each path parameter.
     */
    public function __construct(private PathRecords $resolvers) {}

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
