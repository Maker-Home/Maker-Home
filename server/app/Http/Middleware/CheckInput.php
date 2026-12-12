<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Support\Api\FileBodyRequest;
use App\Support\Api\FormBodyRequest;
use App\Support\Api\RefusalResponse;
use App\Support\Api\ResponseWithheld;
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
 * A body is JSON, but for three types of form request: an opaque body, a plugin's outside system calling
 * in, taken as it arrived; a file ({@see FileBodyRequest}), taken as its bytes whatever it is said to be;
 * and a form ({@see FormBodyRequest}), which is refused sent as anything but a form. An operation that
 * takes a body takes its fields there and not in the query, but for the one field a POST declares in its
 * query ({@see InQuery}), which is refused in the body: a field sent in the wrong place is refused by
 * name, so the input is where the contract says. A GET, HEAD or DELETE takes its fields in its query and
 * carries no body, so a body sent with one is refused, naming each field in it, where Laravel would
 * otherwise read the body's value over the query's.
 *
 * Input is read as it was sent, and what PHP reads of a body on its own is never taken in its place. A
 * multipart body is refused, and so are files: PHP reads such a body into fields and files and leaves the
 * body itself empty. Fields PHP read from a body that is not JSON are refused on an operation whose body
 * is not a form. And a form is taken only whole: PHP drops the pairs past its number of fields, all of
 * them past its largest body, and all but the last of a repeated name, so a form whose pairs are not the
 * fields PHP read is refused rather than run on what is left.
 */
final readonly class CheckInput
{
    /** The methods whose input is a body. */
    private const array BODY_METHODS = ['POST', 'PUT', 'PATCH'];

    /** The methods whose input is the query alone. */
    private const array QUERY_METHODS = ['GET', 'HEAD', 'DELETE'];

    /** A multipart body, which no operation takes. */
    private const string MULTIPART = 'multipart/form-data';

    /** The characters around a body that are not taken as part of it: those PHP's `trim()` removes. */
    private const string AROUND = " \t\n\r\0\x0B";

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
        // The body is read where Laravel keeps it, and never copied whole: trimming a body copies it.
        $sent = ! $file && self::carriesBody($request);
        $opaque = $formRequest !== null && is_subclass_of($formRequest, OpaqueBodyRequest::class);
        $form = $formRequest !== null && is_subclass_of($formRequest, FormBodyRequest::class);
        if (self::mediaType($request) === self::MULTIPART || $request->files->count() > 0) {
            return new RefusalResponse(StandardRefusals::invalidArgument([], 'A body is never multipart: a file is sent as its bytes, and a form as '.FormBodyRequest::CONTENT_TYPE.'.'));
        }
        if ($formRequest !== null && in_array($request->getMethod(), self::QUERY_METHODS, true) && self::carriesBody($request)) {
            return new RefusalResponse(StandardRefusals::invalidArgument($this->sentInBody($request), 'A '.$request->getMethod().' takes its fields in its query and carries no body.'));
        }
        if (! $opaque && ! $form && ! $file && in_array($request->getMethod(), self::BODY_METHODS, true) && ! $request->isJson() && $request->request->count() > 0) {
            return new RefusalResponse(StandardRefusals::invalidArgument([], 'A body is a JSON object, sent as application/json.'));
        }
        if ($form && self::isForm($request) && count(array_filter(explode('&', trim($request->getContent())), static fn (string $pair): bool => $pair !== '')) !== self::leaves($request->request->all())) {
            return new RefusalResponse(StandardRefusals::invalidArgument([], 'The form could not be read whole: each field is sent once, and the form is no larger than the server reads.'));
        }
        if ($sent && $form && ! self::isForm($request)) {
            return new RefusalResponse(StandardRefusals::invalidArgument([], 'A body is a form, sent as '.FormBodyRequest::CONTENT_TYPE.'.'));
        }
        if ($sent && ! $opaque && ! $form && (! $request->isJson() || self::jsonFields($request) === null)) {
            return new RefusalResponse(StandardRefusals::invalidArgument([], 'A body is a JSON object, sent as application/json.'));
        }
        if ($formRequest !== null && ! $opaque && ! $file && in_array($request->getMethod(), self::BODY_METHODS, true)) {
            $misplaced = $this->misplaced($request, $formRequest, $form);
            if ($misplaced !== []) {
                return new RefusalResponse(StandardRefusals::invalidArgument($misplaced));
            }
        }
        if ($formRequest === null) {
            $named = array_keys($request->query->all());
            if ($sent) {
                $named = [...$named, ...array_keys(self::jsonFields($request) ?? [])];
            }
            if ($named !== []) {
                $fields = [];
                foreach ($named as $field) {
                    $fields[(string) $field] = 'The operation takes no such field.';
                }

                return new RefusalResponse(StandardRefusals::invalidArgument($fields));
            }

            return $next($request);
        }
        // A form request bound by an earlier call in the same application would carry that call's input.
        $this->container->forgetInstance($formRequest);
        // The form request copies the request's attributes: it must hold the request's own mark of a withheld answer.
        ResponseWithheld::begin($request);
        // A file's body stays the stream PHP gives: Laravel's own copy of a request would read it whole into a string.
        $made = is_a($formRequest, FileBodyRequest::class, true) ? $formRequest::taken($request, $this->container) : $this->container->make($formRequest);
        $this->container->instance($formRequest, $made);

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
            $sent = $form ? $request->request->all() : (self::jsonFields($request) ?? []);
            if (array_key_exists($inQuery, $sent)) {
                $fields[$inQuery] = 'The operation takes this field in its query, not in its body.';
            }
        }

        return $fields;
    }

    /**
     * Whether a request carries a body: anything but the characters around one that are not taken as
     * part of it. The body is not copied to tell.
     *
     * @param  Request  $request  The request.
     */
    private static function carriesBody(Request $request): bool
    {
        $content = $request->getContent();

        return strspn($content, self::AROUND) !== strlen($content);
    }

    /**
     * The fields of a body that is a JSON object or array, as Laravel decoded it once for the request
     * ({@see Request::json()}); null for a body that is not one.
     *
     * A body that opens as an object or an array and that Laravel decoded to some fields is one, and is
     * not decoded again: even checking it with `json_validate()` would make a whole copy of each string in
     * it. Laravel decodes to no fields a body that is `{}` or `[]`, one that is not JSON, and one that is
     * JSON only once PHP's `trim()` takes the characters around it that JSON does not allow (a NUL or a
     * vertical tab): such a body alone is decoded again, trimmed, as the input check has always read it.
     *
     * @param  Request  $request  The request.
     * @return ?array<array-key, mixed>
     */
    private static function jsonFields(Request $request): ?array
    {
        $content = $request->getContent();
        $first = $content[strspn($content, self::AROUND)] ?? '';
        if ($first !== '{' && $first !== '[') {
            return null;
        }
        $fields = $request->json()->all();
        if ($fields !== []) {
            return $fields;
        }
        $decoded = json_decode(trim($content), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * Whether a body is sent as a form.
     *
     * @param  Request  $request  The request.
     */
    private static function isForm(Request $request): bool
    {
        return self::mediaType($request) === FormBodyRequest::CONTENT_TYPE;
    }

    /**
     * What a body is said to be, without its parameters, in lower case.
     *
     * @param  Request  $request  The request.
     */
    private static function mediaType(Request $request): string
    {
        return strtolower(trim(explode(';', (string) $request->headers->get('Content-Type'), 2)[0]));
    }

    /**
     * How many values a form's fields hold, as PHP read them.
     *
     * @param  array<array-key, mixed>  $fields  The fields.
     */
    private static function leaves(array $fields): int
    {
        $count = 0;
        array_walk_recursive($fields, static function () use (&$count): void {
            $count++;
        });

        return $count;
    }

    /**
     * The fields a body of a GET, HEAD or DELETE names, each refused by name where the body is a JSON
     * object or a form; none where it is neither.
     *
     * @param  Request  $request  The request.
     * @return array<string, string>
     */
    private function sentInBody(Request $request): array
    {
        $decoded = self::jsonFields($request);
        if ($decoded === null) {
            parse_str(trim($request->getContent()), $decoded);
        }
        $sent = array_keys($decoded);
        $fields = [];
        foreach ($sent as $field) {
            $fields[(string) $field] = 'The operation takes this field in its query, and a '.$request->getMethod().' carries no body.';
        }

        return $fields;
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
