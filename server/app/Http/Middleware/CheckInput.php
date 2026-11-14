<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Api\FileBodyRequest;
use App\Support\Api\FormBodyRequest;
use App\Support\Api\RefusalResponse;
use App\Support\Api\StandardRefusals;
use App\Support\Contract\InQuery;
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
 * with no form request takes no input, so any query field or body is refused.
 *
 * A body is JSON, but for three kinds of form request: an opaque body, a provider's outside system calling
 * in, taken as it arrived; a file ({@see FileBodyRequest}), taken as its bytes whatever it is said to be;
 * and a form ({@see FormBodyRequest}), which is refused sent as anything but a form. An operation that
 * takes a body takes its fields there and not in the query, but for the one field a POST declares in its
 * query ({@see InQuery}), which is refused in the body: a field sent in the wrong place is refused by
 * name, so the input is where the contract says.
 */
final readonly class CheckInput
{
    /** The methods whose input is a body. */
    private const array BODY_METHODS = ['POST', 'PUT', 'PATCH'];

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
        $file = $formRequest !== null && is_subclass_of($formRequest, FileBodyRequest::class);
        $body = $file ? '' : trim($request->getContent());
        $opaque = $formRequest !== null && is_subclass_of($formRequest, OpaqueBodyRequest::class);
        $form = $formRequest !== null && is_subclass_of($formRequest, FormBodyRequest::class);
        if ($body !== '' && $form && ! self::isForm($request)) {
            return new RefusalResponse(StandardRefusals::malformed([], 'A body is a form, sent as '.FormBodyRequest::CONTENT_TYPE.'.'));
        }
        if ($body !== '' && ! $opaque && ! $form && (! $request->isJson() || ! is_array(json_decode($body, true)))) {
            return new RefusalResponse(StandardRefusals::malformed([], 'A body is a JSON object, sent as application/json.'));
        }
        if ($formRequest !== null && ! $opaque && ! $file && in_array($request->getMethod(), self::BODY_METHODS, true)) {
            $misplaced = $this->misplaced($request, $formRequest, $form);
            if ($misplaced !== []) {
                return new RefusalResponse(StandardRefusals::malformed($misplaced));
            }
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
     * The fields sent where the operation does not take them: a field of the body sent in the query, and
     * the field a POST takes in its query sent in the body.
     *
     * @param  Request  $request  The request.
     * @param  class-string<FormRequest>  $formRequest  The operation's form request.
     * @param  bool  $form  Whether its body is a form.
     * @return array<string, string> Each such field and what is wrong with it.
     */
    private function misplaced(Request $request, string $formRequest, bool $form): array
    {
        $inQuery = InQuery::fieldOf($formRequest);
        $fields = [];
        foreach (array_keys($request->query->all()) as $field) {
            if ((string) $field !== $inQuery) {
                $fields[(string) $field] = 'The operation takes no such field in its query: a field of the body is sent in the body.';
            }
        }
        if ($inQuery !== null) {
            $sent = $form ? $request->request->all() : (array) json_decode(trim($request->getContent()) ?: '{}', true);
            if (array_key_exists($inQuery, $sent)) {
                $fields[$inQuery] = 'The operation takes this field in its query, not in its body.';
            }
        }

        return $fields;
    }

    /**
     * Whether a body is sent as a form.
     *
     * @param  Request  $request  The request.
     */
    private static function isForm(Request $request): bool
    {
        return strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'), 2)[0])) === FormBodyRequest::CONTENT_TYPE;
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
