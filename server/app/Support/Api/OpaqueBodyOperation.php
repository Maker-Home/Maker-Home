<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Support\Contract\OpaqueBodyRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * Whether a request is to the operation a provider's outside system calls (docs/design.md INT-9,
 * SEC-26): the one whose form request takes an opaque body ({@see OpaqueBodyRequest}).
 *
 * Such a call carries no credential of this API. What it carries in `Authorization` or any other header
 * is the outside system's own proof, which the provider's code reads, so the caller identifiers name
 * nobody for it without reading a credential header, and a header the API would refuse never stops it.
 */
final class OpaqueBodyOperation
{
    /**
     * Whether the request's route is that operation.
     *
     * @param  Request  $request  The request, once routed.
     */
    public static function is(Request $request): bool
    {
        $route = $request->route();
        $controller = $route instanceof Route ? $route->getControllerClass() : null;
        if ($controller === null || ! method_exists($controller, '__invoke')) {
            return false;
        }
        foreach ((new \ReflectionMethod($controller, '__invoke'))->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType && ! $type->isBuiltin() && is_subclass_of($type->getName(), OpaqueBodyRequest::class)) {
                return true;
            }
        }

        return false;
    }
}
