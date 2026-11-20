<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\ApiClient\ApiClient;
use App\ApiClient\ApiTransport;
use App\ApiClient\Refusal;
use Illuminate\Http\Client\Response;

/**
 * What the development bar keeps of a call that can be opened, made from the call as it was sent and
 * answered, so that it never holds a credential (docs/design.md D275, R665).
 *
 * - The headers that carry the caller's token or key, and every cookie, are kept as their name and the
 *   word "hidden" ({@see HIDDEN_HEADERS}); an `Authorization` header keeps its scheme readable, as does
 *   `Proxy-Authorization`.
 * - In a body or a query, the value of a field that holds a credential is masked: the field is kept, and
 *   its value is the word "hidden". Three things find such a field. The names that are a secret
 *   wherever they stand ({@see SECRET_FIELDS}), matched whole and without regard to case. The fields
 *   the contract marks secret on a request, as the generated client carries the mark (a parameter or a
 *   field marked sensitive). And the fields of a response that the contract describes as a one-time code
 *   or a credential shown once, by the schema they stand in ({@see CREDENTIAL_FIELDS}): a `code` or a
 *   `key` is masked there and nowhere else, so a refusal's code, a discount code and a setting's,
 *   a notice's or a profile field's key show. A body is walked with the generated client's class for
 *   it, the operation's request or its answer, so each nested object is read by its own schema. A form's
 *   body is read field by field the same way.
 * - A value that is true or false or a number is never masked: it is no credential. A refusal, the
 *   `error` of an answer that failed, is never masked: its code, its message and its fields show.
 * - A body that is not text (a file, a photo), or that says it is JSON and cannot be read as JSON, is
 *   not kept: its type and its size are.
 * - A body is kept up to a bound in bytes, and one cut there says by how much.
 */
final class ApiCallMasking
{
    /** The bound on a body that is kept, in bytes, where the frontend's configuration sets none. */
    public const int BODY_MOST_BYTES = 262_144;

    /** The word a hidden value is kept as. */
    public const string HIDDEN = 'hidden';

    /**
     * The names of the fields that are a secret wherever they stand, in a body or a query: matched whole
     * and without regard to case.
     *
     * @var list<string>
     */
    public const array SECRET_FIELDS = [
        'password', 'newPassword', 'currentPassword', 'oldPassword',
        'secret', 'clientSecret', 'client_secret', 'signingSecret',
        'token', 'accessToken', 'access_token', 'refreshToken', 'refresh_token', 'idToken', 'id_token', 'oldToken', 'newToken',
        'apiKey', 'privateKey', 'oneTimeCode',
    ];

    /**
     * The fields of the contract's schemas that hold a one-time code or a credential shown once, whose
     * names are no secret elsewhere: by the generated client's class for the schema. The contract marks
     * no value of an answer secret, so each was found in it by its schema's words: the sign-in's code,
     * a printed code and a hardware's set-up code with the QR images that hold them, the authenticator's
     * QR image of its secret, recovery codes, the key an integration key or a hardware is given, and the
     * address of a person's calendar feed, which holds its secret. A test holds each to the contract.
     *
     * @var array<string, list<string>>
     */
    public const array CREDENTIAL_FIELDS = [
        'SignInCode' => ['code'],
        'MadePrintedCode' => ['code', 'qrCode'],
        'HardwareSetUp' => ['code', 'qrCode'],
        'AuthenticatorSetUp' => ['qrCode'],
        'ConfirmedAuthenticator' => ['recoveryCodes'],
        'RegisteredPasskey' => ['recoveryCodes'],
        'RecoveryCodeSet' => ['codes'],
        'MadeIntegrationKey' => ['key'],
        'HardwareKeyHandedOut' => ['key'],
        'CalendarFeedAddress' => ['address'],
    ];

    /**
     * The headers kept as their name and the word "hidden", without regard to case: those that carry the
     * caller's token or key, the browser's handle, and the cookies.
     *
     * @var list<string>
     */
    public const array HIDDEN_HEADERS = ['authorization', 'proxy-authorization', 'cookie', 'set-cookie', 'mh-integration-key', 'mh-hardware-key', 'mh-browser-session'];

    /** The headers whose scheme is kept readable. */
    private const array AUTHORIZATIONS = ['authorization', 'proxy-authorization'];

    /** The field of a failed answer that holds its refusal. */
    private const string REFUSAL_FIELD = 'error';

    /** The namespace of the generated client. */
    private const string CLIENT_NAMESPACE = 'App\\ApiClient\\';

    /** The media types beyond text/* whose bodies are text. */
    private const array TEXT_TYPES = ['application/json', 'application/x-www-form-urlencoded', 'application/xml', 'application/javascript'];

    /** The media type of a form's body. */
    private const string FORM_TYPE = 'application/x-www-form-urlencoded';

    /** The media type of a body the client sends as fields. */
    private const string JSON_TYPE = 'application/json';

    /** The media type of a body that names none. */
    private const string OPAQUE_TYPE = 'application/octet-stream';

    /** @var array<string, array{masked: list<string>, parts: array<string, array{classes: list<class-string>, collection: bool}>}> Each class's shape, as worked out once. */
    private static array $shapes = [];

    /**
     * The call as the development bar opens it, masked.
     *
     * @param  string  $operation  The operation's id; empty where it is not known.
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  array<string, string>  $query  The query's fields.
     * @param  array<string, mixed>|string|null  $body  A JSON body as its fields, an opaque body, or null for none.
     * @param  array<string, string>  $headers  The operation's own headers and markers, as the client gave them.
     * @param  Response  $answer  The answer.
     * @param  int  $milliseconds  How long the call took.
     * @param  int  $mostBytes  The bound on a body that is kept, in bytes.
     */
    public static function detail(
        string $operation,
        string $method,
        string $path,
        array $query,
        #[\SensitiveParameter] array|string|null $body,
        #[\SensitiveParameter] array $headers,
        Response $answer,
        int $milliseconds,
        int $mostBytes,
    ): ApiCallDetail {
        $sent = $answer->transferStats?->getRequest();
        unset($headers[ApiTransport::FIRST_PARTY], $headers[ApiTransport::KEY_ONLY]);
        $requestType = is_array($body) ? self::JSON_TYPE : ($headers['Content-Type'] ?? self::OPAQUE_TYPE);

        return new ApiCallDetail(
            $operation,
            $method,
            $path.($query === [] ? '' : '?'.self::query($query, self::queryMarks($operation))),
            self::headers($sent !== null ? $sent->getHeaders() : $headers),
            $body === null ? null : self::body($body, $requestType, self::requestClasses($operation), $mostBytes),
            $answer->status(),
            $milliseconds,
            self::headers($answer->headers()),
            self::body($answer->body(), $answer->header('Content-Type'), $answer->successful() ? self::answerClasses($operation) : [], $mostBytes, ! $answer->successful()),
        );
    }

    /**
     * Headers masked, one line for each value.
     *
     * @param  array<array-key, mixed>  $headers  Each header's value, or its list of values, by its name.
     * @return list<array{name: string, value: string}>
     */
    public static function headers(#[\SensitiveParameter] array $headers): array
    {
        $lines = [];
        foreach ($headers as $name => $values) {
            $name = (string) $name;
            foreach (is_array($values) ? $values : [$values] as $value) {
                $value = is_scalar($value) ? (string) $value : '';
                $lines[] = ['name' => $name, 'value' => self::headerValue($name, $value)];
            }
        }

        return $lines;
    }

    /**
     * A query masked, as the address carries it: the names that are always a secret, and those given.
     *
     * @param  array<string, string>  $query  The query's fields.
     * @param  list<string>  $marked  The names the contract marks on the operation.
     */
    public static function query(#[\SensitiveParameter] array $query, array $marked = []): string
    {
        $masked = [];
        foreach ($query as $name => $value) {
            $masked[$name] = self::secret((string) $name, $marked) ? self::HIDDEN : $value;
        }

        return http_build_query($masked, '', '&', PHP_QUERY_RFC3986);
    }

    /**
     * A body as it is kept: masked, cut at the bound, or, where it is not text, its type and size alone.
     *
     * @param  array<array-key, mixed>|string  $body  The body as fields, or as its bytes.
     * @param  string  $type  Its media type; empty where it named none.
     * @param  list<class-string>  $classes  The generated client's classes for it; none where it is not known.
     * @param  int  $mostBytes  The bound, in bytes.
     * @param  bool  $failed  Whether it is the body of an answer that failed, whose refusal is shown whole.
     */
    public static function body(#[\SensitiveParameter] array|string $body, string $type, array $classes, int $mostBytes, bool $failed = false): ApiCallBody
    {
        if (is_array($body)) {
            $bytes = strlen((string) json_encode($body, JSON_UNESCAPED_SLASHES));

            return self::cut($type, $bytes, (string) json_encode(self::fields($body, $classes, $failed), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $mostBytes);
        }
        $bytes = strlen($body);
        if ($body === '') {
            return new ApiCallBody($type, 0, '');
        }
        if (! self::isText($type) || ! mb_check_encoding($body, 'UTF-8')) {
            return new ApiCallBody($type, $bytes, null);
        }
        if (self::isJson($type)) {
            try {
                $decoded = json_decode($body, false, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                return new ApiCallBody($type, $bytes, null);
            }

            return self::cut($type, $bytes, (string) json_encode(self::fields($decoded, $classes, $failed), JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), $mostBytes);
        }
        if (self::mediaType($type) === self::FORM_TYPE) {
            return self::cut($type, $bytes, self::form($body, self::shapeOf($classes)['masked']), $mostBytes);
        }

        return self::cut($type, $bytes, $body, $mostBytes);
    }

    /**
     * A decoded body with every field that holds a credential masked, each nested object read by its own
     * schema where the classes given name it.
     *
     * @param  \stdClass|array<array-key, mixed>|scalar|null  $value  A decoded value: an object, a list, a map or a scalar.
     * @param  list<class-string>  $classes  The generated client's classes for it; none where it is not known.
     * @param  bool  $failed  Whether it is the body of an answer that failed, whose refusal is shown whole.
     * @return mixed The same shape, masked.
     */
    public static function fields(#[\SensitiveParameter] mixed $value, array $classes = [], bool $failed = false): mixed
    {
        if ($value instanceof \stdClass) {
            return (object) self::object((array) $value, $classes, $failed);
        }
        if (! is_array($value)) {
            return $value;
        }
        if (array_is_list($value)) {
            return array_map(static fn (mixed $item): mixed => self::fields($item, $classes), $value);
        }

        return self::object($value, $classes, $failed);
    }

    /**
     * The names the contract marks secret among an operation's own parameters, which travel in its
     * query: each marked sensitive on the generated client's method.
     *
     * @param  string  $operation  The operation's id, the name of the client's method.
     * @return list<string> Empty where the client has no such method.
     */
    public static function queryMarks(string $operation): array
    {
        $method = self::method($operation);
        $names = [];
        foreach ($method?->getParameters() ?? [] as $parameter) {
            if (self::partsOf($parameter->getType(), null) === [] && $parameter->getAttributes(\SensitiveParameter::class) !== []) {
                $names[] = $parameter->getName();
            }
        }

        return $names;
    }

    /**
     * The generated client's classes for an operation's request body: the parts its method takes.
     *
     * @param  string  $operation  The operation's id.
     * @return list<class-string> Empty where the client has no such method.
     */
    public static function requestClasses(string $operation): array
    {
        $classes = [];
        foreach (self::method($operation)?->getParameters() ?? [] as $parameter) {
            $classes = [...$classes, ...self::partsOf($parameter->getType(), null)];
        }

        return $classes;
    }

    /**
     * The generated client's classes for an operation's answer: what its method returns, but a refusal.
     *
     * @param  string  $operation  The operation's id.
     * @return list<class-string> Empty where the client has no such method.
     */
    public static function answerClasses(string $operation): array
    {
        $method = self::method($operation);

        return $method === null ? [] : array_values(array_filter(self::partsOf($method->getReturnType(), null), static fn (string $class): bool => $class !== Refusal::class));
    }

    /**
     * The names masked in an object of the classes given, beside the names that are always a secret:
     * the fields the contract marks sensitive and those {@see CREDENTIAL_FIELDS} names.
     *
     * @param  list<class-string>  $classes  The classes.
     * @return list<string>
     */
    public static function maskedIn(array $classes): array
    {
        return self::shapeOf($classes)['masked'];
    }

    /**
     * Whether a media type is JSON.
     *
     * @param  string  $type  The media type, perhaps with its parameters.
     */
    public static function isJson(string $type): bool
    {
        $media = self::mediaType($type);

        return $media === self::JSON_TYPE || str_ends_with($media, '+json');
    }

    /**
     * An object's fields masked by the shape of its classes.
     *
     * @param  array<array-key, mixed>  $fields  The fields.
     * @param  list<class-string>  $classes  Its classes.
     * @param  bool  $failed  Whether it is the body of an answer that failed, whose refusal is shown whole.
     * @return array<array-key, mixed>
     */
    private static function object(#[\SensitiveParameter] array $fields, array $classes, bool $failed): array
    {
        $shape = self::shapeOf($classes);
        $masked = [];
        foreach ($fields as $name => $inner) {
            $name = (string) $name;
            if ($failed && $name === self::REFUSAL_FIELD) {
                $masked[$name] = $inner;
            } elseif (self::secret($name, $shape['masked']) && self::maskable($inner)) {
                $masked[$name] = self::HIDDEN;
            } elseif (isset($shape['parts'][$name])) {
                $part = $shape['parts'][$name];
                $masked[$name] = $part['collection'] ? self::items($inner, $part['classes']) : self::fields($inner, $part['classes']);
            } else {
                $masked[$name] = self::fields($inner, []);
            }
        }

        return $masked;
    }

    /**
     * The items of a list or a map, each masked by the classes given.
     *
     * @param  \stdClass|array<array-key, mixed>|scalar|null  $value  The list or the map; anything else is read as one value.
     * @param  list<class-string>  $classes  The classes of each item.
     * @return mixed The same shape, masked.
     */
    private static function items(#[\SensitiveParameter] mixed $value, array $classes): mixed
    {
        if ($value instanceof \stdClass) {
            return (object) array_map(static fn (mixed $item): mixed => self::fields($item, $classes), (array) $value);
        }
        if (is_array($value)) {
            return array_map(static fn (mixed $item): mixed => self::fields($item, $classes), $value);
        }

        return self::fields($value, $classes);
    }

    /**
     * The shape of an object of the classes given, put together: the names masked in it, lower case,
     * and the parts its fields hold.
     *
     * @param  list<class-string>  $classes  The classes.
     * @return array{masked: list<string>, parts: array<string, array{classes: list<class-string>, collection: bool}>}
     */
    private static function shapeOf(array $classes): array
    {
        $masked = array_map(strtolower(...), self::SECRET_FIELDS);
        $parts = [];
        foreach ($classes as $class) {
            $shape = self::shape($class);
            $masked = [...$masked, ...$shape['masked']];
            $parts = [...$parts, ...$shape['parts']];
        }

        return ['masked' => array_values(array_unique($masked)), 'parts' => $parts];
    }

    /**
     * The shape of one class of the generated client: the fields it marks sensitive that hold a value,
     * with those {@see CREDENTIAL_FIELDS} names for it, lower case, and the parts its other fields hold.
     *
     * @param  class-string  $class  The class.
     * @return array{masked: list<string>, parts: array<string, array{classes: list<class-string>, collection: bool}>}
     */
    private static function shape(string $class): array
    {
        if (isset(self::$shapes[$class])) {
            return self::$shapes[$class];
        }
        $short = substr($class, strlen(self::CLIENT_NAMESPACE));
        $masked = array_map(strtolower(...), self::CREDENTIAL_FIELDS[$short] ?? []);
        $parts = [];
        $constructor = (new \ReflectionClass($class))->getConstructor();
        $doc = (string) $constructor?->getDocComment();
        foreach ($constructor?->getParameters() ?? [] as $parameter) {
            preg_match('/@param\s+(.+?)\s+\$'.preg_quote($parameter->getName(), '/').'\b/', $doc, $found);
            $classes = self::partsOf($parameter->getType(), $found[1] ?? null);
            if ($classes !== []) {
                $parts[$parameter->getName()] = ['classes' => $classes, 'collection' => self::isCollection($parameter->getType())];
            } elseif ($parameter->getAttributes(\SensitiveParameter::class) !== []) {
                $masked[] = strtolower($parameter->getName());
            }
        }

        return self::$shapes[$class] = ['masked' => array_values(array_unique($masked)), 'parts' => $parts];
    }

    /**
     * The generated client's method for an operation.
     *
     * @param  string  $operation  The operation's id.
     */
    private static function method(string $operation): ?\ReflectionMethod
    {
        return $operation !== '' && method_exists(ApiClient::class, $operation) ? new \ReflectionMethod(ApiClient::class, $operation) : null;
    }

    /**
     * Whether a parameter holds a list or a map of its parts, rather than one.
     *
     * @param  ?\ReflectionType  $type  The parameter's declared type.
     */
    private static function isCollection(?\ReflectionType $type): bool
    {
        $named = $type instanceof \ReflectionNamedType ? [$type] : ($type instanceof \ReflectionUnionType ? $type->getTypes() : []);
        foreach ($named as $one) {
            if ($one instanceof \ReflectionNamedType && $one->getName() === 'array') {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a value can hold a credential: a text, or a list or an object of them; never true or
     * false, a number, or nothing.
     *
     * @param  \stdClass|array<array-key, mixed>|scalar|null  $value  The value.
     */
    private static function maskable(#[\SensitiveParameter] mixed $value): bool
    {
        return is_string($value) || is_array($value) || $value instanceof \stdClass;
    }

    /**
     * The generated client's classes a parameter holds: its declared type, or for a list or a map, the
     * classes its doc comment names inside it. An enum is a value, not a part.
     *
     * @param  ?\ReflectionType  $type  The parameter's declared type.
     * @param  ?string  $documented  The type its doc comment gives, where it gives one.
     * @return list<class-string>
     */
    private static function partsOf(?\ReflectionType $type, ?string $documented): array
    {
        $named = $type instanceof \ReflectionNamedType ? [$type] : ($type instanceof \ReflectionUnionType ? $type->getTypes() : []);
        $parts = [];
        foreach ($named as $one) {
            if (! $one instanceof \ReflectionNamedType) {
                continue;
            }
            if (! $one->isBuiltin() && str_starts_with($one->getName(), self::CLIENT_NAMESPACE) && self::isPart($one->getName())) {
                $parts[] = $one->getName();
            } elseif ($one->getName() === 'array' && $documented !== null) {
                preg_match_all('/\b[A-Z][A-Za-z0-9]*\b/', $documented, $found);
                foreach ($found[0] as $short) {
                    $class = self::CLIENT_NAMESPACE.$short;
                    if (self::isPart($class)) {
                        $parts[] = $class;
                    }
                }
            }
        }

        return $parts;
    }

    /**
     * Whether a name is a class of the generated client that holds fields: not an enum, whose value is
     * the field's own.
     *
     * @param  string  $class  The class's name.
     *
     * @phpstan-assert-if-true class-string $class
     */
    private static function isPart(string $class): bool
    {
        return class_exists($class) && ! enum_exists($class);
    }

    /**
     * A header's value as it is kept.
     *
     * @param  string  $name  The header's name.
     * @param  string  $value  Its value as sent.
     */
    private static function headerValue(string $name, #[\SensitiveParameter] string $value): string
    {
        $lower = strtolower($name);
        if (! in_array($lower, self::HIDDEN_HEADERS, true)) {
            return $value;
        }
        if (in_array($lower, self::AUTHORIZATIONS, true) && preg_match('/^([A-Za-z][A-Za-z0-9!#$%&\'*+.^_`|~-]*)\s+\S/', $value, $scheme) === 1) {
            return $scheme[1].' '.self::HIDDEN;
        }

        return self::HIDDEN;
    }

    /**
     * A form's body with the value of every field that holds a secret masked.
     *
     * @param  string  $body  The body, as `name=value` pairs joined by `&`.
     * @param  list<string>  $names  The names masked, lower case.
     */
    private static function form(#[\SensitiveParameter] string $body, array $names): string
    {
        $pairs = [];
        foreach (explode('&', $body) as $pair) {
            $parts = explode('=', $pair, 2);
            $name = urldecode($parts[0]);
            $pairs[] = count($parts) === 2 && self::secret(preg_replace('/\[.*$/', '', $name) ?? $name, $names) ? $parts[0].'='.self::HIDDEN : $pair;
        }

        return implode('&', $pairs);
    }

    /**
     * A masked text cut at the bound, saying by how much.
     *
     * @param  string  $type  The body's media type.
     * @param  int  $bytes  Its size as sent.
     * @param  string  $text  The masked text.
     * @param  int  $mostBytes  The bound, in bytes.
     */
    private static function cut(string $type, int $bytes, string $text, int $mostBytes): ApiCallBody
    {
        if (strlen($text) <= $mostBytes) {
            return new ApiCallBody($type, $bytes, $text);
        }
        $kept = mb_strcut($text, 0, max(0, $mostBytes), 'UTF-8');

        return new ApiCallBody($type, $bytes, $kept, strlen($text) - strlen($kept));
    }

    /**
     * Whether a field's name is one whose value is masked: always a secret, or among those given.
     *
     * @param  string  $name  The field's name.
     * @param  list<string>  $names  The names masked beside those, in any case.
     */
    private static function secret(string $name, array $names): bool
    {
        $lower = strtolower($name);

        return in_array($lower, array_map(strtolower(...), [...self::SECRET_FIELDS, ...$names]), true);
    }

    /**
     * Whether a body of a media type is text.
     *
     * @param  string  $type  The media type, perhaps with its parameters.
     */
    private static function isText(string $type): bool
    {
        $media = self::mediaType($type);

        return str_starts_with($media, 'text/') || in_array($media, self::TEXT_TYPES, true)
            || str_ends_with($media, '+json') || str_ends_with($media, '+xml');
    }

    /**
     * A media type without its parameters, in lower case.
     *
     * @param  string  $type  The media type as named.
     */
    private static function mediaType(string $type): string
    {
        return strtolower(trim(explode(';', $type, 2)[0]));
    }
}
