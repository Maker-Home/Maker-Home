<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Contracts\Capabilities\WebhookResponse;
use App\Contracts\ShapedPathRecordResource;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Permissions\BuiltInHolder;
use App\Http\Middleware\RequireIfMatch;
use App\Http\Requests\ApiRequest;
use App\Support\Api\CountedTarget;
use App\Support\Api\FormBodyRequest;
use App\Support\Api\OperationDeclaration;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PageRequest;
use App\Support\Api\PathRecords;
use App\Support\Api\RecordTag;
use App\Support\Api\RefusalResponse;
use App\Support\Api\TokenChoice;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\PathParameterSchemas;
use App\Support\Contract\RespondsWithFileRange;
use App\Support\Contract\SchemaRegistry;
use App\Support\Permissions\RoutePermission;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Routing\Route;

/**
 * One operation as the contract writes it, from what its route, controller, form request and resource
 * classes declare (API-1, API-10).
 *
 * The route gives the method, the path and the declarations; the controller's folder gives the tag and
 * its name the id; its class header gives the summary, its first sentence up to a colon, and the
 * description, the rest of it; the form request gives the query or the body, and the return type of
 * `__invoke` the answer. The rest follows by the API's own rules. Security: a public operation takes no
 * credential or a key; another takes a person's token, with or without a frontend's key, and a key
 * alone, which does whatever its permissions allow and stands for a reauthentication (PRM-14), unless the
 * operation is closed to delegated credentials, `x-credentialChange`, a value of
 * `x-catalogues.credentialChanges`, because it changes how its caller's own person signs in or makes a
 * personal token or a key; a public operation with an opaque body is a plugin's outside system calling
 * in, and has no key; an operation that only a first-party frontend's marked key may call, `x-firstParty`,
 * requires the key, alone where it is public and beside the person's token where it is not (API-13), and
 * takes the three values a marked key states beside the caller's address, which it must state
 * ({@see ContractFrame::FIRST_PARTY_PARAMETERS}). Refusals: every one the operation can answer, the API
 * layer's and its own, as {@see OperationDeclaration::answerableRefusals()} lists them, each under the
 * status of its type; a status whose one code is a shared answer's refers to it
 * ({@see ContractFrame::SHARED_REFUSALS}). Headers: every answer carries its request id; every answer
 * that is not public carries no-store, and so does every answer of a first-party operation, which may
 * also carry the browser's handle; the success of an operation that answers a record carrying a version
 * tag carries the tag as `ETag` ({@see RecordTag::carries()}), and no page, file or refusal does. A permission the route declares for the caller's own records alone is
 * `x-ownRecords`; an operation about the person its path names, which answers a caller who may not see
 * what it needs of that person as not found, is `x-namesPerson`, the visibility classes of that person a
 * caller must see to be answered; a limit also counted by what the call is aimed at is
 * `x-rateLimitTarget`, what it is counted by and the field or the path's parameter that names it
 * ({@see CountedTarget::contract()}); a limit that also counts as a failure an ordinary answer the
 * operation's code marks as one is `x-countsMarkedResponses`. Bodies: a file body is
 * `application/octet-stream`, its bytes as they are; a form body is `application/x-www-form-urlencoded`,
 * the form's fields; any other is JSON; a stored file answered is any type, its bytes as an attachment,
 * with the headers that say so; a text document answered is text of the media type its class names. An
 * operation refused without an `Idempotency-Key` takes it as a required parameter. A write that takes its
 * record's version tag ({@see RequireIfMatch::of()}) takes `If-Match` as a required parameter and is
 * `x-ifMatch` with the name it is of and, for a record given in several shapes, the schemas of those
 * shapes, any of whose tags it takes, in the order they are tried, its refusals of a missing and a stale
 * tag among its refusals; one that takes none is `x-ifMatch` with its reason (API-26). It stops, rather
 * than write a guess, at a controller with no header, a body under 204, a page of a list whose request
 * has no page fields, and an answer that may not be given, so is not found, where the operation cannot
 * answer not found.
 */
final readonly class OperationDescriber
{
    /** What a success says, by status. */
    private const array SUCCESS = [200 => 'The answer.', 201 => 'Made.', 202 => 'Taken.', 204 => 'Done. No content.'];

    /** What the key a call is refused without says. */
    private const string REQUIRED_KEY = 'A value of the caller\'s choosing, of printable ASCII characters and no space, new for each new request and the same for a repeat of one. The operation is refused without it, so that a repeat does it once, and a repeat with the same value is answered with the first result (API-4).';

    /** What the version tag a write takes says. */
    private const string IF_MATCH = 'The record\'s `etag` as it was read, asked of a caller who is given the record: the call is refused without it, and where the record has changed since.';

    /** What the range of a file answers, beside the whole file. */
    private const string FILE_RANGE_RESPONSE = 'The file from the byte `Range: bytes=N-` asked for to its end, where that byte is inside it, with the same headers as the whole file and its Content-Range. Any other range is answered with the whole file.';

    /** What a stored file's answer says. */
    private const string FILE_RESPONSE = 'The file, its bytes of the type they are, sent as an attachment that is never shown as a page and that nothing along the way may keep.';

    /** The headers of a stored file's answer beside those of every answer: each says how a browser takes it. */
    private const array FILE_HEADERS = [
        'Content-Disposition' => ['description' => 'Always an attachment, with the name the file is saved under.', 'schema' => ['type' => 'string', 'pattern' => '^attachment;']],
        'X-Content-Type-Options' => ['description' => 'Always nosniff: the type is the file\'s own, never guessed.', 'schema' => ['type' => 'string', 'enum' => ['nosniff']]],
        'Content-Security-Policy' => ['description' => 'A sandbox with no source of its own, so a file opened in place anyway runs nothing.', 'schema' => ['type' => 'string']],
    ];

    /**
     * @param  OperationDeclarations  $declarations  Reads the route's declarations.
     * @param  TypeSchemas  $types  Writes the answer's schema.
     * @param  RuleSchemas  $rules  Writes the input's schema.
     * @param  DeclaredTypes  $docs  Reads the summary.
     * @param  PathParameterSchemas  $pathParameters  What path parameters that are not ids hold.
     * @param  PathRecords  $paths  The answer of each record a write's version tag is of, which says its shapes.
     */
    public function __construct(
        private OperationDeclarations $declarations,
        private TypeSchemas $types,
        private RuleSchemas $rules,
        private DeclaredTypes $docs,
        private PathParameterSchemas $pathParameters,
        private PathRecords $paths,
    ) {}

    /**
     * How a route names its operation in a message: `<operationId> (<METHOD> <path>)`.
     */
    public function label(Route $route): string
    {
        return ($this->declarations->operationId($route) ?? '(no controller)').' ('.$route->methods()[0].' /'.$route->uri().')';
    }

    /**
     * The operation, and the schemas of its path's parameters.
     *
     * @param  Route  $route  An operation's route.
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @return array{method: string, path: string, tag: string, operationId: string, operation: array<string, mixed>, pathParameters: array<string, array<string, mixed>>}
     *
     * @throws ContractError Naming the operation and each thing it does not declare.
     */
    public function describe(Route $route, SchemaRegistry $registry): array
    {
        $label = $this->label($route);
        try {
            return $this->describeDeclared($route, $this->declarations->read($route), $registry);
        } catch (\LogicException|ContractError $exception) {
            $problems = $exception instanceof ContractError ? $exception->problems : [$exception->getMessage()];

            throw new ContractError(array_map(static fn (string $problem): string => "{$label}: {$problem}", $problems));
        }
    }

    /**
     * The operation, once its declarations are read.
     *
     * @param  OperationDeclaration  $declared  What it declares.
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @return array{method: string, path: string, tag: string, operationId: string, operation: array<string, mixed>, pathParameters: array<string, array<string, mixed>>}
     *
     * @throws ContractError For what it does not declare.
     */
    private function describeDeclared(Route $route, OperationDeclaration $declared, SchemaRegistry $registry): array
    {
        if (str_contains($route->uri(), '?}')) {
            throw new ContractError(['a path parameter is optional, and every one is required']);
        }
        if (! class_exists($declared->controller)) {
            throw new ContractError(["its controller {$declared->controller} is not a class"]);
        }
        $controller = new \ReflectionClass($declared->controller);
        if (! $controller->hasMethod('__invoke')) {
            throw new ContractError(["its controller {$declared->controller} has no __invoke"]);
        }
        $invoke = $controller->getMethod('__invoke');
        $problems = [];
        $pathParameters = [];
        foreach ($route->parameterNames() as $name) {
            try {
                $pathParameters[$name] = $this->pathParameter($name, $registry);
            } catch (ContractError $error) {
                $problems = [...$problems, ...$error->problems];
            }
        }
        $input = ['query' => [], 'body' => null, 'opaque' => false, 'file' => false, 'form' => false];
        $answer = ['schema' => null];
        try {
            $input = $this->rules->input($this->requestOf($invoke), $declared->method, $registry);
        } catch (ContractError $error) {
            $problems = [...$problems, ...$error->problems];
        }
        try {
            $answer = $this->types->getResponseSchema($invoke, $registry);
        } catch (ContractError $error) {
            $problems = [...$problems, ...$error->problems];
        }
        if ($declared->responseStatus === 204 && ($answer['schema'] !== null || ($answer['file'] ?? false) || isset($answer['text']))) {
            $problems[] = 'it declares the answer status 204, which has no body, and answers a body';
        }
        $queryFields = array_column($input['query'], 'name');
        if (($answer['page'] ?? false) && array_diff(ContractFrame::PAGE_PARAMETERS, $queryFields) !== []) {
            $problems[] = 'it answers a page of a list, and its request does not declare the page fields '.implode(', ', array_slice(ContractFrame::PAGE_PARAMETERS, 0, -1)).' and '.ContractFrame::PAGE_PARAMETERS[count(ContractFrame::PAGE_PARAMETERS) - 1];
        }
        if ($this->docs->summary($controller) === null) {
            $problems[] = "its controller {$declared->controller} has no doc comment, whose first sentence is the operation's summary";
        } elseif ($this->docs->description($controller) === null) {
            $problems[] = "its controller {$declared->controller}'s doc comment is one sentence; what follows it is the operation's description (API-9)";
        }
        if (($answer['withheld'] ?? false) && ! in_array(RefusalCode::PermissionMissing, $declared->answerableRefusals(), true)) {
            $problems[] = 'its answer is a record that may not be given, which is refused as a missing permission, and it can be refused no permission; it declares the refusal permissionMissing';
        }
        if ($problems !== []) {
            throw new ContractError($problems);
        }

        $operation = ['tags' => [$this->tagOf($declared->controller)]];
        $summary = $this->docs->summary($controller);
        if ($summary !== null) {
            $operation['summary'] = $summary;
        }
        $description = $this->docs->description($controller);
        if ($description !== null) {
            $operation['description'] = $description;
        }
        $operation += [
            'operationId' => $declared->operationId,
            // The key it asks, worked out from its route or named on it; absent for one built-in alone.
            ...($declared->builtInAlone ? [] : ['x-permission' => $declared->permissionKey ?? 'public']),
            // Its built-in holders: any one of them, or each to the record of its path parameter.
            ...self::builtIn($declared),
            // The keys its own code asks a second time, and those only a field, a report or a page reads.
            ...($declared->alsoAsks !== [] ? ['x-alsoAsks' => $declared->alsoAsks] : []),
            'x-rateLimitClass' => $declared->rateLimitClass->value,
            'x-reauthentication' => $declared->reauthentication->value,
            // The scopes it declares and, where a narrowed personal token's choice decides it, the entries of
            // the choice that include it by its permission's area and its method (API-18, API-24).
            'x-scopes' => array_values(array_unique(array_map(static fn (TokenScope $scope): string => $scope->value, [
                ...$declared->scopes,
                // Read from the key, never from the catalogue the process loaded, so a new key's entries are written
                // on the run that adds it.
                ...(TokenChoice::decides($declared) && $declared->permissionKey !== null ? TokenChoice::entriesIncluding($declared->permissionKey, $declared->method !== 'GET') : []),
            ]))),
            // A permission held through a relationship reaches the caller's own records alone.
            ...($declared->ownRecordsOnly ? ['x-ownRecords' => true] : []),
            // A person the caller may not see is answered as not found, as an id that names nobody (SEC-10):
            // the classes of that person a caller must see to be answered.
            ...($declared->namesPathPerson ? ['x-namesPerson' => self::classValues($declared->pathPersonClasses)] : []),
            // Only a marked key may call it, whatever its permission (API-13).
            ...($declared->firstParty ? ['x-firstParty' => true] : []),
            // It changes how its caller's own person signs in, or makes a credential, and shuts out a personal
            // token and a key alone (PRM-14).
            ...($declared->credentialChange !== null ? ['x-credentialChange' => $declared->credentialChange->value] : []),
            // Its limit is also counted by what the call is aimed at (SEC-7).
            ...($declared->rateLimitTarget !== null ? ['x-rateLimitTarget' => $declared->rateLimitTarget->contract()] : []),
            // Its limit also counts as a failure an ordinary answer its code marks as one (SEC-7).
            ...($declared->countsMarkedResponses ? ['x-countsMarkedResponses' => true] : []),
            // Whether it takes its record's version tag, and of which record, or why not (API-26).
            ...($declared->ifMatchOf !== null ? ['x-ifMatch' => [RequireIfMatch::OF => $declared->ifMatchOf, ...$this->shapesOf($declared->ifMatchOf)]] : []),
            ...($declared->noIfMatch !== null ? ['x-ifMatch' => [RequireIfMatch::NONE => $declared->noIfMatch->value]] : []),
            'security' => $this->security($declared, $input['opaque']),
            'parameters' => $this->parameters($declared, $input['query'], $input['opaque']),
        ];
        if ($input['opaque']) {
            $operation['requestBody'] = ['required' => true, 'content' => ['*/*' => ['x-opaqueBody' => true, 'schema' => ['type' => 'string', 'format' => 'binary']]]];
        } elseif ($input['file'] ?? false) {
            $operation['requestBody'] = [
                'description' => 'The file, its bytes as they are. Its type is decided from its bytes; what it is called or said to be is never read.',
                'required' => true,
                'content' => ['application/octet-stream' => ['schema' => ['type' => 'string', 'format' => 'binary']]],
            ];
        } elseif ($input['body'] !== null) {
            $body = $input['body'];
            $reference = $registry->reference($declared->operationId.'Request', 'the input of '.$declared->operationId, static function () use ($body): array {
                $schema = ['type' => 'object', 'additionalProperties' => false];
                if ($body['names'] !== []) {
                    $schema['required'] = $body['names'];
                }
                if (isset($body['minProperties'])) {
                    $schema['minProperties'] = $body['minProperties'];
                }
                if (isset($body['description'])) {
                    $schema['description'] = $body['description'];
                }
                if (isset($body['examples'])) {
                    $schema['examples'] = $body['examples'];
                }

                return [...$schema, 'properties' => $body['properties']];
            });
            $operation['requestBody'] = ['required' => true, 'content' => [($input['form'] ?? false) ? FormBodyRequest::CONTENT_TYPE : 'application/json' => ['schema' => $reference]]];
        }
        $operation['responses'] = $this->responses($declared, $answer['schema'], $answer['opaque'] ?? false, $answer['file'] ?? false, $answer['text'] ?? null, $answer['tagged'] ?? false);
        if ($controller->getAttributes(RespondsWithFileRange::class) !== []) {
            $operation['responses'] = $this->withFileRange($operation['responses'], $answer['file'] ?? false);
        }

        return [
            'method' => strtolower($declared->method),
            'path' => '/'.$route->uri(),
            'tag' => $operation['tags'][0],
            'operationId' => $declared->operationId,
            'operation' => $operation,
            'pathParameters' => $pathParameters,
        ];
    }

    /**
     * The operation's tag: the folder its controller is in, in lowerCamelCase.
     *
     * @param  string  $controller  The controller's class.
     */
    public function tagOf(string $controller): string
    {
        return RoutePermission::tagOf($controller);
    }

    /**
     * The contract's `x-builtIn` of an operation built-in for somebody: `for`, whom any one of answers, with
     * `goodStanding` among them where good standing gives it, or `forEach`, the relationship to the record of
     * each path parameter, all of which a caller must stand in; nothing for one built-in for nobody.
     *
     * @param  OperationDeclaration  $declared  What the operation declares.
     * @return array{}|array{'x-builtIn': array{for?: list<string>, forEach?: array<string, string>}}
     */
    private static function builtIn(OperationDeclaration $declared): array
    {
        $for = array_values(array_unique([...$declared->builtInFor, ...($declared->grantedInGoodStanding ? [BuiltInHolder::GoodStanding->value] : [])]));
        $builtIn = [
            ...($for !== [] ? ['for' => $for] : []),
            ...($declared->builtInForEach !== [] ? ['forEach' => $declared->builtInForEach] : []),
        ];

        return $builtIn === [] ? [] : ['x-builtIn' => $builtIn];
    }

    /**
     * The form request an operation's controller takes; null where it takes none, or where what it takes
     * is not one an operation can, which {@see describe()} reports.
     *
     * @param  Route  $route  The operation's route.
     * @return ?class-string<ApiRequest>
     */
    public function request(Route $route): ?string
    {
        $controller = $route->getControllerClass();
        if (! is_string($controller) || ! method_exists($controller, '__invoke')) {
            return null;
        }
        try {
            return $this->requestOf(new \ReflectionMethod($controller, '__invoke'));
        } catch (ContractError) {
            return null;
        }
    }

    /**
     * The form request `__invoke` takes, if any.
     *
     * @param  \ReflectionMethod  $invoke  The controller's `__invoke`.
     * @return ?class-string<ApiRequest>
     *
     * @throws ContractError When it takes a form request that is not an operation's, or two.
     */
    private function requestOf(\ReflectionMethod $invoke): ?string
    {
        $found = null;
        foreach ($invoke->getParameters() as $parameter) {
            $type = $parameter->getType();
            $name = $type instanceof \ReflectionNamedType && ! $type->isBuiltin() ? $type->getName() : null;
            if ($name === null || ! is_a($name, FormRequest::class, true)) {
                continue;
            }
            if (! is_a($name, ApiRequest::class, true)) {
                throw new ContractError(["{$name} is a form request that is not an ApiRequest"]);
            }
            if ($found !== null) {
                throw new ContractError(['__invoke takes two form requests']);
            }
            $found = $name;
        }

        return $found;
    }

    /**
     * The schema of a path parameter, as a parameter of the contract.
     *
     * @param  string  $name  The parameter's name.
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @return array<string, mixed>
     *
     * @throws ContractError When it is not an id and nothing declares it.
     */
    private function pathParameter(string $name, SchemaRegistry $registry): array
    {
        $declared = $this->pathParameters->declared($name);
        if ($declared !== null) {
            if ($declared['enum'] !== null) {
                $schema = $this->types->enum($declared['enum'], $registry);
            } else {
                $schema = ['type' => 'string', 'pattern' => $declared['pattern']];
                if ($declared['maxLength'] !== null) {
                    $schema['maxLength'] = $declared['maxLength'];
                }
            }

            return ['name' => $name, 'in' => 'path', 'required' => true, 'description' => $declared['description'], 'schema' => $schema];
        }
        if (preg_match('/^([a-z][A-Za-z0-9]*)Id$/', $name, $match) === 1) {
            $words = strtolower((string) preg_replace('/(?<=[a-z0-9])([A-Z])/', ' $1', $match[1]));

            return ['name' => $name, 'in' => 'path', 'required' => true, 'description' => "The {$words}'s id.", 'schema' => SchemaRegistry::refTo(ContractFrame::ID_SCHEMA)];
        }
        throw new ContractError(["the path parameter {$name} is not an id, and nothing declares what it holds"]);
    }

    /**
     * Who may call, as the contract's security requirements.
     *
     * @param  OperationDeclaration  $declared  What the operation declares.
     * @param  bool  $opaque  Whether its body is opaque: an outside system's notice, which comes with no key.
     * @return list<array<string, list<string>>|\stdClass>
     */
    private function security(OperationDeclaration $declared, bool $opaque): array
    {
        if ($declared->firstParty) {
            return $declared->isPublic() ? [['integrationKey' => []]] : [['personToken' => [], 'integrationKey' => []]];
        }
        if ($declared->isPublic()) {
            return $opaque ? [new \stdClass] : [new \stdClass, ['integrationKey' => []]];
        }
        $security = [['personToken' => []], ['personToken' => [], 'integrationKey' => []]];
        if ($declared->credentialChange === null) {
            $security[] = ['integrationKey' => []];
        }

        return $security;
    }

    /**
     * The operation's parameters: the idempotency key, the record's version tag, the stated address, then its query. An outside
     * system calling in with an opaque body comes with no key, so it states no address. A first-party
     * operation states the address it must, and the three values of a marked key, in its place.
     *
     * @param  OperationDeclaration  $declared  What the operation declares.
     * @param  list<array{name: string, required: bool, description?: string, schema: array<string, mixed>}>  $query  Its query's fields.
     * @param  bool  $opaque  Whether its body is opaque.
     * @return list<array<string, mixed>>
     */
    private function parameters(OperationDeclaration $declared, array $query, bool $opaque): array
    {
        $parameters = [];
        if ($declared->requiresIdempotencyKey) {
            $shared = ContractFrame::PARAMETERS[ContractFrame::IDEMPOTENCY_KEY];
            $parameters[] = ['name' => $shared['name'], 'in' => $shared['in'], 'required' => true, 'description' => self::REQUIRED_KEY, 'schema' => $shared['schema']];
        } elseif ($declared->takesIdempotencyKey) {
            $parameters[] = ['$ref' => '#/components/parameters/'.ContractFrame::IDEMPOTENCY_KEY];
        }
        if ($declared->ifMatchOf !== null) {
            $parameters[] = ['name' => RequireIfMatch::HEADER, 'in' => 'header', 'required' => true, 'description' => self::IF_MATCH, 'schema' => ['type' => 'string', 'pattern' => RecordTag::PATTERN]];
        }
        if ($declared->firstParty) {
            foreach (ContractFrame::FIRST_PARTY_PARAMETERS as $name) {
                $parameters[] = ['$ref' => '#/components/parameters/'.$name];
            }
        } elseif (! $opaque) {
            $parameters[] = ['$ref' => '#/components/parameters/'.ContractFrame::CALLER_ADDRESS];
            $parameters[] = ['$ref' => '#/components/parameters/'.ContractFrame::CALLER_KEY];
        }
        foreach ($query as $field) {
            $shared = ContractFrame::PARAMETERS[$field['name']] ?? null;
            if ($shared !== null && in_array($field['name'], ContractFrame::PAGE_PARAMETERS, true)
                && ! $field['required'] && ! isset($field['description']) && self::sameSchema(array_diff_key($shared['schema'], ['default' => true]), $field['schema'])) {
                $parameters[] = ['$ref' => '#/components/parameters/'.$field['name']];

                continue;
            }
            // A page field written apart from the shared one keeps the shared words, and a limit its default, unless it says its own.
            if ($shared !== null && in_array($field['name'], ContractFrame::PAGE_PARAMETERS, true)) {
                $field['description'] ??= $shared['description'];
                if ($field['name'] === 'limit' && ! isset($field['schema']['default']) && is_int($field['schema']['maximum'] ?? null)) {
                    $field['schema']['default'] = PageRequest::defaultLimit($field['schema']['maximum']);
                }
            }
            $parameter = ['name' => $field['name'], 'in' => 'query', 'required' => $field['required']];
            if (isset($field['description'])) {
                $parameter['description'] = $field['description'];
            }
            $parameters[] = [...$parameter, 'schema' => $field['schema']];
        }

        return $parameters;
    }

    /**
     * Visibility classes as the contract writes them: their values, sorted.
     *
     * @param  list<VisibilityClass>  $classes  The classes.
     * @return list<string>
     */
    private static function classValues(array $classes): array
    {
        $values = array_map(static fn (VisibilityClass $class): string => $class->value, $classes);
        sort($values);

        return $values;
    }

    /**
     * Whether two schemas of plain keywords say the same, in whatever order their keywords are written.
     *
     * @param  array<string, mixed>  $one  A schema.
     * @param  array<string, mixed>  $other  Another.
     */
    private static function sameSchema(array $one, array $other): bool
    {
        ksort($one);
        ksort($other);

        return $one === $other;
    }

    /**
     * The answers of an operation that answers a range of its file too ({@see RespondsWithFileRange}): its file's
     * answer, and beside it the range from a byte to the end, 206 with its `Content-Range`.
     *
     * @param  array<int, array<string, mixed>>  $responses  Its answers, by status, the file's at 200.
     * @param  bool  $file  Whether it answers a stored file.
     * @return array<int, array<string, mixed>> By status.
     *
     * @throws ContractError When it answers no stored file, or the file's answer is not at 200.
     */
    private function withFileRange(array $responses, bool $file): array
    {
        if (! $file || ! isset($responses[200]['headers']) || ! is_array($responses[200]['headers'])) {
            throw new ContractError(['it is marked as answering a range of a file, and its answer at 200 is no stored file']);
        }
        $range = $responses[200];
        $range['description'] = self::FILE_RANGE_RESPONSE;
        $range['headers'] = [...$responses[200]['headers'], 'Content-Range' => ['description' => 'The bytes given, from the one asked for to the last, and the file\'s whole size: `bytes N-L/S`.', 'schema' => ['type' => 'string', 'pattern' => '^bytes [0-9]+-[0-9]+/[0-9]+$']]];
        $responses[206] = $range;
        ksort($responses);

        return $responses;
    }

    /**
     * The operation's answers, by status.
     *
     * @param  OperationDeclaration  $declared  What the operation declares.
     * @param  ?array<string, mixed>  $body  The schema of a success's body; null for none.
     * @param  bool  $opaque  Whether it may answer a plugin's short text, beside no body.
     * @param  bool  $file  Whether it answers a stored file.
     * @param  ?string  $text  The media type of the text document it answers; null for none.
     * @param  bool  $tagged  Whether the record it answers carries a version tag, which its success sends as `ETag`.
     * @return array<int, array<string, mixed>> By status.
     */
    private function responses(OperationDeclaration $declared, ?array $body, bool $opaque = false, bool $file = false, ?string $text = null, bool $tagged = false): array
    {
        $public = $declared->isPublic() && ! $declared->firstParty;
        $status = $declared->responseStatus ?? ($body === null && $text === null ? 204 : 200);
        $headers = $declared->firstParty ? ['MH-Browser-Session' => ['$ref' => '#/components/headers/'.ContractFrame::BROWSER_SESSION]] : [];
        if (! $public) {
            $headers['Cache-Control'] = ['$ref' => '#/components/headers/'.ContractFrame::NO_STORE];
        }
        $headers['MH-Request-Id'] = ['$ref' => '#/components/headers/'.ContractFrame::REQUEST_ID];
        $success = ['description' => self::SUCCESS[$status] ?? 'The answer.', 'headers' => $headers];
        if ($tagged) {
            $success['headers']['ETag'] = ['$ref' => '#/components/headers/'.ContractFrame::ETAG];
        }
        if ($body !== null) {
            $success['content'] = ['application/json' => ['schema' => $body]];
        }
        if ($file) {
            $status = $declared->responseStatus ?? 200;
            $success = [
                'description' => self::FILE_RESPONSE,
                'headers' => [...$headers, 'Cache-Control' => ['$ref' => '#/components/headers/'.ContractFrame::NO_STORE], ...self::FILE_HEADERS],
                'content' => ['*/*' => ['schema' => ['type' => 'string', 'format' => 'binary']]],
            ];
        }
        if ($text !== null) {
            $success['content'] = [$text => ['schema' => ['type' => 'string', 'minLength' => 1]]];
        }
        $responses = [$status => $success];
        if ($opaque) {
            // One status of success, which its sender reads as received: the plugin's short text, or an empty body.
            $schema = ['schema' => ['type' => 'string', 'maxLength' => WebhookResponse::MAX_LENGTH, 'pattern' => '^[\x20-\x7E]{0,'.WebhookResponse::MAX_LENGTH.'}$']];
            $responses = [200 => [
                'description' => 'The plugin\'s own answer to a call it proved, for its outside system to read, as plain text or as a short XML document, or an empty body where it gave none; a call that is not proven is never answered with the plugin\'s words.',
                'headers' => $headers,
                'content' => ['text/plain' => $schema, 'text/xml' => $schema],
            ]];
        }

        $groups = [];
        foreach ($declared->answerableRefusals() as $code) {
            $groups[RefusalResponse::statusOf($code->type())][] = $code->value;
        }
        foreach ($groups as $codeStatus => $codes) {
            $responses[$codeStatus] = $declared->firstParty ? ContractFrame::refusalResponse($codeStatus, $codes, firstParty: true) : $this->refusalResponse($codeStatus, $codes);
        }
        ksort($responses);

        return $responses;
    }

    /**
     * The answer for one refusal status: the shared one where its one code is all it carries, else its own.
     *
     * @param  list<string>  $codes  The codes it carries.
     * @return array<string, mixed>
     */
    private function refusalResponse(int $status, array $codes): array
    {
        foreach (ContractFrame::SHARED_REFUSALS as $name => $code) {
            if ($codes === [$code->value]) {
                return ['$ref' => '#/components/responses/'.$name];
            }
        }

        return ContractFrame::refusalResponse($status, $codes);
    }

    /**
     * The shapes of a record given in several, as `x-ifMatch` lists them: each shape's schema, in the order the
     * check tries them, each once; none for a record of one shape.
     *
     * @param  string  $name  The name the write's tag is of.
     * @return array<string, list<string>>
     */
    private function shapesOf(string $name): array
    {
        $answer = $this->paths->hasResource($name) ? $this->paths->getResource($name) : null;
        if (! $answer instanceof ShapedPathRecordResource) {
            return [];
        }

        return [RequireIfMatch::SHAPES => array_values(array_unique(array_map(static fn (string $class): string => lcfirst((new \ReflectionClass($class))->getShortName()), $answer->shapes())))];
    }
}
