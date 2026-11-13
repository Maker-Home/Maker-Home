<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Contract\OpaqueBodyRequest;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\Response;

/**
 * Step eight of an operation (docs/design.md SEC-17): the input, checked against the operation's form
 * request before any code acts on it.
 *
 * The form request is the one parameter of the controller's `__invoke` that is a form request. It is made
 * and validated here, in its place in the layer, and handed to the controller as it is, so it is never
 * validated twice. A field it does not declare is refused (`App\Http\Requests\ApiRequest`). An operation
 * with no form request takes no input, so any query field or body is refused. A body is JSON, but for an
 * operation whose form request takes an opaque body, a provider's outside system calling in, whose body is
 * taken as it arrived.
 */
final readonly class CheckInput
{
    /**
     * @param  Container  $container  Laravel's container, which makes and validates a form request.
     */
    public function __construct(private Container $container) {}

    /**
     * Check the input.
     *
     * @param  Request  $request  The request.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     *
     * @throws ValidationException When the form request refuses the input.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $formRequest = $this->formRequestOf($route instanceof Route ? $route : null);
        $body = trim($request->getContent());
        $opaque = $formRequest !== null && is_subclass_of($formRequest, OpaqueBodyRequest::class);
        if ($body !== '' && ! $opaque && (! $request->isJson() || ! is_array(json_decode($body, true)))) {
            return new RefusalResponse(StandardRefusals::malformed([], 'A body is a JSON object, sent as application/json.'));
        }
        if ($formRequest === null) {
            $sent = array_keys($request->query->all());
            if ($body !== '') {
                $sent = [...$sent, ...array_keys((array) json_decode($body, true))];
            }
            if ($sent !== []) {
                $fields = [];
                foreach ($sent as $field) {
                    $fields[(string) $field] = 'The operation takes no such field.';
                }

                return new RefusalResponse(StandardRefusals::malformed($fields));
            }

            return $next($request);
        }
        // A form request bound by an earlier call in the same application would carry that call's input.
        $this->container->forgetInstance($formRequest);
        $this->container->instance($formRequest, $this->container->make($formRequest));

        return $next($request);
    }

    /**
     * The form request the operation's controller takes, if any.
     *
     * @param  ?Route  $route  The request's route, or null when it has none.
     * @return ?class-string<FormRequest>
     */
    private function formRequestOf(?Route $route): ?string
    {
        $controller = $route?->getControllerClass();
        if ($controller === null || ! method_exists($controller, '__invoke')) {
            return null;
        }
        foreach ((new \ReflectionMethod($controller, '__invoke'))->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType && ! $type->isBuiltin() && is_subclass_of($type->getName(), FormRequest::class)) {
                return $type->getName();
            }
        }

        return null;
    }
}
