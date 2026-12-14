<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Support\Contract\ClientType;

/**
 * Writes the reference frontend's client from the contract (docs/design.md API-1, R45), the way any
 * client could be generated from the same file: `referenceFrontend/app/ApiClient`, namespace
 * `App\ApiClient`.
 *
 * - `ApiClient`: one typed method per operation, in the contract's order. It answers the success's
 *   class, `true` for a success with no body, or the text of a body that is not JSON; any other status
 *   answers the `Refusal` the envelope holds.
 * - One `final readonly` class per object schema, with `fromArray()` and `toArray()`, and one per object
 *   written inside another, named for where it is. A field of a request that may be left out is
 *   `Omitted::Field` until it is given; a field of an answer that may be missing is null.
 * - One enum per schema of values and per catalogue a client needs, unless a schema already holds the
 *   catalogue's values.
 * - `ApiTransport`, the PHP interface the frontend implements over Laravel's HTTP client, which adds the
 *   frontend's key, the person's token, the stated address and the request id to each call. A method of
 *   an operation the contract marks `x-firstParty` hands it the marker `MH-First-Party`, and one that is
 *   also key-only, permission `public`, the marker `MH-Key-Only` beside it, so the transport sends the
 *   browser's handle, device and the frontend's address only where they belong and no person's token
 *   where none belongs (docs/design.md API-13, API-16). The headers the transport states itself are
 *   never a method's arguments.
 * - `ApiPool`: one method for each read (GET) that is not first-party, with the client method's name,
 *   arguments and document, built from the same lines, giving a `PendingCall` in place of the answer;
 *   the pool sends the calls waiting at once through the transport's `sendTogether()`, and each call's
 *   `answer()` is what the client's method answers. A write and a first-party read are sent alone.
 * - `OperationReauthentications`: the reauthentication each operation asks, by its id, as the contract declares it, so a
 *   screen knows before it sends whether a reauthentication will be asked (D200).
 * - `OperationPermissions`: what the contract states of each operation's permission, by its id
 *   (`x-permission`, `x-builtIn`, `x-alsoAsks`), typed by the catalogues' enums, so a screen draws a
 *   control disabled for a person who lacks what its operation asks (PRM-1, API-10).
 * - A field the contract marks `x-secret`, and every body that carries one, is a parameter marked
 *   `#[\SensitiveParameter]`, as is the body the transport sends, so a trace never prints a secret
 *   (LOG-3, R269).
 *
 * Every file is typed throughout and carries a doc comment on every function, as the standards ask of
 * code written by hand. The same contract always gives the same files.
 */
final class ClientGenerator
{
    /** The client's namespace. */
    public const string NAMESPACE = 'App\\ApiClient';

    /** The enum class of each catalogue a client needs. */
    private const array CATALOGUES = [
        'areas' => 'Area',
        'relationships' => 'Relationship',
        'builtInHolders' => 'BuiltInHolder',
        'verbs' => 'Verb',
        'permissions' => 'PermissionKey',
        'rateLimitClasses' => 'RateLimitClass',
        'reauthentication' => 'Reauthentication',
        'scopes' => 'Scope',
        'visibilityClasses' => 'VisibilityClass',
        'hooks' => 'HookName',
        'taskLists' => 'TaskListKey',
        'refusalCodes' => 'RefusalCode',
        'hardwareLayouts' => 'HardwareLayout',
        'hardwareTypes' => 'HardwareType',
    ];

    /**
     * The marks of a catalogue's rows that a client reads, each a method of the catalogue's enum that
     * answers whether a value's row carries it (R190, R283): a screen then tells a permission held by
     * standing alone from one a role gives, offers releases only for a type of hardware that takes them
     * (HW-15), marks legacy hardware, which may call over plain HTTP (SEC-68), and offers as a door only a
     * type that holds a latch (HW-16, HW-17).
     */
    private const array MARKS = [
        'permissions' => ['grantedInGoodStanding'],
        'hardwareTypes' => ['takesReleases', 'plainHttp', 'hasLatch'],
    ];

    /**
     * The lists of a catalogue's rows that a client reads, each naming the catalogue its values are of:
     * a method of the catalogue's enum that answers a value's list as cases of that catalogue's enum, or
     * null where its row has none. A screen then offers a type of hardware's layouts by name (HW-9).
     */
    private const array LISTS = [
        'hardwareTypes' => ['layouts' => 'hardwareLayouts'],
    ];

    /**
     * The fields of a catalogue's rows that a client reads whole, each a method of the catalogue's enum
     * that answers a value's field as the catalogue gives it, a text as a string and an object as an array:
     * Set up then sends a type of hardware's preset with no read of the contract, and shows a key or sends it
     * as the type's key delivery says (HW-4), a piece's page draws its settings' form (HW-17), New hardware offers
     * only the types of credential a type may read and the places it may be located at (ACC-24), and the permission screens name an area, a
     * relationship, a built-in holder and a verb by their words (PRM-1).
     */
    private const array FIELDS = [
        'areas' => ['title'],
        'relationships' => ['title'],
        'builtInHolders' => ['title'],
        'verbs' => ['label'],
        'hardwareTypes' => ['preset', 'credentialTypes', 'locationTypes', 'keyDelivery', 'settings'],
    ];

    /**
     * The tables a client reads whole, each a generated class whose one static method answers its rows as
     * typed arrays: by class, where the rows are in the contract (a path of keys from its top), the
     * method's name, and the fields kept, each renamed, or null for every field. The permission screens
     * draw their rows and their cards from these (PRM-1, API-10).
     *
     * @var array<string, array{path: list<string>, method: string, fields: ?array<string, string>, about: string}>
     */
    private const array TABLES = [
        'PermissionRows' => ['path' => ['x-catalogues', 'permissionRows'], 'method' => 'rows', 'fields' => null, 'about' => 'The rows of the permission grid, x-catalogues.permissionRows: each row\'s name, title, area and group, its cells\' sentences and its extra ticks, in the order a screen draws them.'],
        'ApiTags' => ['path' => ['tags'], 'method' => 'tags', 'fields' => ['name' => 'name', 'x-area' => 'area', 'x-displayName' => 'title'], 'about' => 'The API\'s tags, in the contract\'s order: each tag\'s name, the area its permissions are in (x-area) and its title (x-displayName).'],
    ];

    /** The names the client's own files take. */
    private const array OWN = ['ApiTags', 'PermissionRows', 'ApiClient', 'ApiPool', 'ApiTransport', 'PendingCall', 'Decode', 'FileAnswer', 'OperationPermissions', 'OperationReauthentications', 'Omitted', 'UnexpectedAnswer'];

    /** The type of a form body. */
    private const string FORM = 'application/x-www-form-urlencoded';

    /** The type of a file body. */
    private const string FILE = 'application/octet-stream';

    /**
     * The headers the transport sets itself: the stated address on every call, the carried key on a call
     * for a browser that holds a key of its own, and the browser's handle, its device and the frontend's address on a
     * first-party one.
     */
    private const array TRANSPORT_HEADERS = ['mh-caller-address', 'mh-caller-key', 'mh-browser-session', 'mh-caller-device', 'mh-frontend-origin'];

    /** The marker of a call to an operation only a first-party frontend may make. It is never sent. */
    public const string FIRST_PARTY_MARKER = 'MH-First-Party';

    /** The marker of a first-party call made with the frontend's key alone, with no person's token. It is never sent. */
    public const string KEY_ONLY_MARKER = 'MH-Key-Only';

    /** The marker a generated file carries. */
    private const string GENERATED = 'Generated by `mh api generate` from api/openapi.json. Do not edit it: change the server\'s code and generate it again.';

    /** @var array<string, mixed> The contract being written. */
    private array $contract = [];

    /** @var array<string, string> Class name to file text. */
    private array $files = [];

    /** @var array<string, string> Class name to what it was made from, which stops two schemas taking one name. */
    private array $origins = [];

    /** @var array<string, list<int|string>> Enum class to its values. */
    private array $enums = [];

    /** @var array<string, true> The schemas a request body reaches. */
    private array $requestSide = [];

    /** @var list<string> The pool's methods, one for each read that may be sent with others, in the contract's order. */
    private array $poolMethods = [];

    /**
     * Write the client into a folder: every generated file, and no other PHP file left there.
     *
     * @param  array<string, mixed>  $contract  The decoded contract.
     * @param  string  $folder  The client's folder.
     * @return int How many files were written.
     *
     * @throws \RuntimeException When the folder cannot be made.
     */
    public function write(array $contract, string $folder): int
    {
        $files = $this->files($contract);
        if (! is_dir($folder) && ! mkdir($folder, 0775, true) && ! is_dir($folder)) {
            throw new \RuntimeException("The folder {$folder} cannot be made.");
        }
        foreach (glob($folder.'/*.php') ?: [] as $existing) {
            if (! isset($files[basename($existing)])) {
                unlink($existing);
            }
        }
        foreach ($files as $name => $text) {
            file_put_contents($folder.'/'.$name, $text);
        }

        return count($files);
    }

    /**
     * The client's files, by file name in name order.
     *
     * @param  array<string, mixed>  $contract  The decoded contract.
     * @return array<string, string>
     *
     * @throws \LogicException When the contract has a form the client cannot carry.
     */
    public function files(array $contract): array
    {
        $this->contract = $contract;
        $this->files = [];
        $this->origins = array_fill_keys(self::OWN, 'the client');
        $this->enums = [];
        $this->requestSide = [];
        $this->poolMethods = [];
        $schemas = $this->schemas();
        foreach ($this->operations() as $operation) {
            $this->markRequestSide($operation['requestBody']['content']['application/json']['schema'] ?? null);
            $this->markRequestSide($operation['requestBody']['content'][self::FORM]['schema'] ?? null);
        }
        $this->catalogueEnums();
        foreach (self::TABLES as $class => $table) {
            $this->files[$class] = $this->tableClass($class, $table);
        }
        $names = array_keys($schemas);
        sort($names, SORT_STRING);
        foreach ($names as $name) {
            $this->named($name);
        }
        $this->files['ApiClient'] = $this->client();
        $this->files['ApiPool'] = $this->pool();
        $this->files['PendingCall'] = $this->pendingCall();
        $this->files['ApiTransport'] = $this->transport();
        $this->files['Decode'] = $this->decoder();
        $this->files['FileAnswer'] = $this->fileResponse();
        $this->files['OperationPermissions'] = $this->operationPermissions();
        $this->files['OperationReauthentications'] = $this->operationReauthentications();
        $this->files['Omitted'] = $this->omitted();
        $this->files['UnexpectedAnswer'] = $this->unexpectedResponse();
        ksort($this->files, SORT_STRING);
        $written = [];
        foreach ($this->files as $class => $text) {
            $written[$class.'.php'] = $text;
        }

        return $written;
    }

    /**
     * The named schemas.
     *
     * @return array<string, array<string, mixed>>
     */
    private function schemas(): array
    {
        $schemas = $this->contract['components']['schemas'] ?? null;
        if (! is_array($schemas)) {
            return [];
        }

        /** @var array<string, array<string, mixed>> $schemas */
        return $schemas;
    }

    /**
     * Every operation, in the contract's order, with its method, path and the path's parameters.
     *
     * @return list<array<string, mixed>>
     */
    private function operations(): array
    {
        $operations = [];
        $paths = is_array($this->contract['paths'] ?? null) ? $this->contract['paths'] : [];
        foreach ($paths as $path => $item) {
            if (! is_array($item)) {
                continue;
            }
            foreach (['get', 'put', 'post', 'patch', 'delete'] as $method) {
                if (is_array($item[$method] ?? null)) {
                    $shared = is_array($item['parameters'] ?? null) ? $item['parameters'] : [];
                    $operations[] = [...$item[$method], 'method' => strtoupper($method), 'path' => (string) $path,
                        'parameters' => [...$shared, ...(is_array($item[$method]['parameters'] ?? null) ? $item[$method]['parameters'] : [])]];
                }
            }
        }

        return $operations;
    }

    /**
     * Mark the named schemas a request body reaches, whose left-out fields are `Omitted`.
     *
     * @param  array<mixed>|scalar|null  $schema  A schema.
     */
    private function markRequestSide(mixed $schema): void
    {
        if (! is_array($schema)) {
            return;
        }
        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            $name = $this->refName($schema['$ref']);
            if (isset($this->requestSide[$name])) {
                return;
            }
            $this->requestSide[$name] = true;
            $schema = $this->schemas()[$name] ?? [];
        }
        foreach (['items', 'additionalProperties'] as $word) {
            $this->markRequestSide($schema[$word] ?? null);
        }
        foreach (['properties', 'oneOf'] as $word) {
            foreach (is_array($schema[$word] ?? null) ? $schema[$word] : [] as $inner) {
                $this->markRequestSide($inner);
            }
        }
    }

    /**
     * Write the class or enum of a named schema, if it is one, and say how a field of it is carried.
     *
     * @param  string  $name  The schema's name.
     */
    private function named(string $name): ClientType
    {
        $schema = $this->schemas()[$name] ?? throw new \LogicException("The contract has no schema {$name}.");
        $class = ucfirst($name);
        if (isset($schema['enum']) && is_array($schema['enum'])) {
            return $this->enumType($class, array_values($schema['enum']), (string) ($schema['description'] ?? ''), 'the schema '.$name);
        }
        if ($this->isObjectClass($schema)) {
            if (! isset($this->files[$class])) {
                $this->claim($class, 'the schema '.$name);
                $this->files[$class] = '';
                $this->files[$class] = $this->objectClass($class, $schema, isset($this->requestSide[$name]));
            }

            return $this->classType($class);
        }

        return $this->type($schema, $class, isset($this->requestSide[$name]));
    }

    /**
     * Whether a schema is written as a class: an object with named fields.
     *
     * @param  array<mixed>  $schema  The schema.
     */
    private function isObjectClass(array $schema): bool
    {
        $type = $schema['type'] ?? null;

        return ($type === 'object' || (is_array($type) && in_array('object', $type, true))) && is_array($schema['properties'] ?? null) && $schema['properties'] !== [];
    }

    /**
     * Whether the alternatives of a `oneOf` are more than a schema or null: each a plain type or a list of
     * text, with null among them, as a value whose form is the type of the field it is for.
     *
     * @param  array<mixed>  $alternatives  The alternatives.
     */
    private static function isPlainOrTextList(array $alternatives): bool
    {
        if (count($alternatives) < 3 || ! in_array(['type' => 'null'], $alternatives, true)) {
            return false;
        }
        foreach ($alternatives as $alternative) {
            $plain = is_array($alternative) && count($alternative) === 1 && in_array($alternative['type'] ?? null, ['string', 'number', 'integer', 'boolean', 'null'], true);
            if (! $plain && $alternative !== ['type' => 'array', 'items' => ['type' => 'string']]) {
                return false;
            }
        }

        return true;
    }

    /**
     * How the client carries a schema.
     *
     * @param  array<mixed>  $schema  The schema.
     * @param  string  $context  The class name an inner class or enum takes.
     * @param  bool  $requestSide  Whether a request carries it.
     *
     * @throws \LogicException For a form the client cannot carry.
     */
    private function type(array $schema, string $context, bool $requestSide): ClientType
    {
        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            $named = $this->named($this->refName($schema['$ref']));

            return $requestSide ? $named : $named->orUnknownValue();
        }
        if (($schema['x-freeForm'] ?? false) === true && ($schema['type'] ?? null) === 'object') {
            // A free-form object stays one when it is empty or keyed by numbers (ADM-57).
            return new ClientType('\\stdClass', '\\stdClass', 'Decode::asTreeObject({v})', '{v}', '\\stdClass');
        }
        if (is_array($schema['oneOf'] ?? null) && self::isPlainOrTextList($schema['oneOf'])) {
            // A value of one of several plain types or a list of text, as the field it is for takes it.
            return new ClientType(
                'string|int|float|bool|array|null',
                'string|int|float|bool|list<string>|null',
                'is_array({v}) ? array_map(static fn (mixed $item): string => Decode::asString($item), Decode::asList({v})) : (({v}) === null ? null : Decode::asScalar({v}))',
                '{v}',
                'string|int|float|bool|array|null',
                true,
            );
        }
        if (is_array($schema['oneOf'] ?? null)) {
            $others = array_values(array_filter($schema['oneOf'], static fn (mixed $alternative): bool => $alternative !== ['type' => 'null']));
            if (count($others) !== 1 || count($schema['oneOf']) !== 2 || ! is_array($others[0])) {
                throw new \LogicException("{$context}: a oneOf other than a schema or null has no PHP type here.");
            }

            return $this->type($others[0], $context, $requestSide)->orNull();
        }
        $types = isset($schema['type']) ? (is_array($schema['type']) ? array_values($schema['type']) : [$schema['type']]) : [];
        $nullable = in_array('null', $types, true);
        $types = array_values(array_filter($types, static fn (mixed $type): bool => $type !== 'null'));
        if (isset($schema['enum']) && is_array($schema['enum'])) {
            $values = array_values(array_filter($schema['enum'], static fn (mixed $value): bool => $value !== null));
            $type = $this->enumType($this->sameValuesEnum($values) ?? $context, $values, (string) ($schema['description'] ?? ''), $context);
            $type = $requestSide ? $type : $type->orUnknownValue();
        } elseif ($types === []) {
            // A free-form value is JSON's own tree, each object a \stdClass and each list a list, so a value
            // read and sent back keeps its types.
            return new ClientType('string|int|float|bool|array|\\stdClass|null', 'string|int|float|bool|list<mixed>|\\stdClass|null', 'Decode::asTree({v})', '{v}', 'string|int|float|bool|array|\\stdClass|null', true);
        } elseif (count($types) > 1) {
            if (array_diff($types, ['string', 'number', 'integer', 'boolean']) !== []) {
                throw new \LogicException("{$context}: the types ".implode(', ', $types).' have no PHP type here.');
            }
            $type = new ClientType('string|int|float|bool', 'string|int|float|bool', 'Decode::asScalar({v})', '{v}', 'string|int|float|bool');
        } else {
            $type = $this->singleType((string) $types[0], $schema, $context, $requestSide);
        }

        return $nullable ? $type->orNull() : $type;
    }

    /**
     * How the client carries a schema of one type.
     *
     * @param  string  $type  The type.
     * @param  array<mixed>  $schema  The schema.
     * @param  string  $context  The class name an inner class or enum takes.
     * @param  bool  $requestSide  Whether a request carries it.
     *
     * @throws \LogicException For a form the client cannot carry.
     */
    private function singleType(string $type, array $schema, string $context, bool $requestSide): ClientType
    {
        return match ($type) {
            'string' => ($schema['format'] ?? null) === 'date-time'
                ? new ClientType('\DateTimeImmutable', '\DateTimeImmutable', 'Decode::asMoment({v})', 'Decode::moment({v})', 'string')
                : new ClientType('string', 'string', 'Decode::asString({v})', '{v}', 'string'),
            'integer' => new ClientType('int', 'int', 'Decode::asInt({v})', '{v}', 'int'),
            'number' => new ClientType('float', 'float', 'Decode::asFloat({v})', '{v}', 'float'),
            'boolean' => new ClientType('bool', 'bool', 'Decode::asBool({v})', '{v}', 'bool'),
            'array' => $this->listType(is_array($schema['items'] ?? null) ? $schema['items'] : [], $context, $requestSide),
            'object' => $this->objectType($schema, $context, $requestSide),
            default => throw new \LogicException("{$context}: the type {$type} has no PHP type here."),
        };
    }

    /**
     * A list.
     *
     * @param  array<mixed>  $items  The items' schema.
     * @param  string  $context  The class name an inner class or enum takes.
     * @param  bool  $requestSide  Whether a request carries it.
     */
    private function listType(array $items, string $context, bool $requestSide): ClientType
    {
        $item = $this->type($items, $context, $requestSide);
        $decode = 'array_map(static fn (mixed $item): '.$item->native.' => '.$item->decodes('$item').', Decode::asList({v}))';
        $encode = $item->encode === '{v}' ? '{v}' : 'array_map(static fn ('.$item->native.' $item): '.$item->encodedNative.' => '.$item->encodes('$item').', {v})';

        return new ClientType('array', 'list<'.$item->doc.'>', $decode, $encode, 'array');
    }

    /**
     * An object: a class of its own when it names its fields, else a map.
     *
     * @param  array<mixed>  $schema  The schema.
     * @param  string  $context  The class name it takes.
     * @param  bool  $requestSide  Whether a request carries it.
     */
    private function objectType(array $schema, string $context, bool $requestSide): ClientType
    {
        if ($this->isObjectClass($schema)) {
            if (! isset($this->files[$context])) {
                $this->claim($context, 'an object inside another');
                $this->files[$context] = '';
                $this->files[$context] = $this->objectClass($context, $schema, $requestSide);
            }

            return $this->classType($context);
        }
        $values = $schema['additionalProperties'] ?? true;
        if (! is_array($values)) {
            return new ClientType('array', 'array<string, mixed>', 'Decode::asObject({v})', '{v}', 'array');
        }
        $value = $this->type($values, $context.'Value', $requestSide);
        $decode = 'array_map(static fn (mixed $item): '.$value->native.' => '.$value->decodes('$item').', Decode::asObject({v}))';
        $encode = $value->encode === '{v}' ? '{v}' : 'array_map(static fn ('.$value->native.' $item): '.$value->encodedNative.' => '.$value->encodes('$item').', {v})';

        return new ClientType('array', 'array<string, '.$value->doc.'>', $decode, $encode, 'array');
    }

    /**
     * A generated class.
     *
     * @param  string  $class  The class.
     */
    private function classType(string $class): ClientType
    {
        return new ClientType($class, $class, $class.'::fromArray(Decode::asObject({v}))', '{v}->toArray()', 'array');
    }

    /**
     * An enum of values, written once.
     *
     * @param  string  $class  The enum's class.
     * @param  list<mixed>  $values  Its values.
     * @param  string  $description  What it is.
     * @param  string  $origin  What it is made from.
     *
     * @throws \LogicException When the class is taken by other values.
     */
    private function enumType(string $class, array $values, string $description, string $origin): ClientType
    {
        $values = array_map(static fn (mixed $value): int|string => is_int($value) ? $value : (string) (is_scalar($value) ? $value : ''), $values);
        if (isset($this->enums[$class])) {
            if ($this->enums[$class] !== $values) {
                throw new \LogicException("The enum {$class} would hold two lists of values ({$origin}).");
            }
        } else {
            $this->claim($class, $origin);
            $this->enums[$class] = $values;
            $this->files[$class] = $this->enumFile($class, $values, $description);
        }
        $backing = is_int($values[0] ?? '') ? 'int' : 'string';

        return new ClientType($class, $class, 'Decode::case('.$class.'::class, Decode::as'.ucfirst($backing).'({v}))', '{v}->value', $backing, false, $class);
    }

    /**
     * The enum written already that holds exactly these values, if any.
     *
     * @param  list<mixed>  $values  The values.
     */
    private function sameValuesEnum(array $values): ?string
    {
        foreach ($this->enums as $class => $known) {
            if ($known === $values) {
                return $class;
            }
        }

        return null;
    }

    /**
     * Take a class name for one origin.
     *
     * @param  string  $class  The class name.
     * @param  string  $origin  What it is made from.
     *
     * @throws \LogicException When another origin has it.
     */
    private function claim(string $class, string $origin): void
    {
        if (isset($this->origins[$class]) && $this->origins[$class] !== $origin) {
            throw new \LogicException("The client's class {$class} would be both {$this->origins[$class]} and {$origin}.");
        }
        $this->origins[$class] = $origin;
    }

    /**
     * The name a reference points at.
     *
     * @param  string  $reference  The reference.
     */
    private function refName(string $reference): string
    {
        return substr($reference, (int) strrpos($reference, '/') + 1);
    }

    /**
     * The enums of the catalogues a client needs, written first so a schema that holds the same values
     * is carried by the catalogue's enum.
     */
    private function catalogueEnums(): void
    {
        $catalogues = is_array($this->contract['x-catalogues'] ?? null) ? $this->contract['x-catalogues'] : [];
        foreach (self::CATALOGUES as $key => $class) {
            $catalogue = $catalogues[$key] ?? null;
            if (! is_array($catalogue)) {
                continue;
            }
            // A list of named rows is read as rows by their names.
            if (array_is_list($catalogue) && $catalogue !== [] && array_filter($catalogue, static fn (mixed $row): bool => ! is_array($row) || ! is_string($row['name'] ?? null)) === []) {
                $catalogue = array_column($catalogue, null, 'name');
            }
            $values = array_is_list($catalogue) ? $catalogue : array_map('strval', array_keys($catalogue));
            $this->enumType($class, $values, "The values of x-catalogues.{$key}.", 'the catalogue '.$key);
            foreach (array_is_list($catalogue) ? [] : self::MARKS[$key] ?? [] as $mark) {
                $this->files[$class] = substr($this->files[$class], 0, -2).$this->markMethod($key, $catalogue, $mark)."}\n";
            }
            foreach (array_is_list($catalogue) ? [] : self::LISTS[$key] ?? [] as $list => $of) {
                $this->files[$class] = substr($this->files[$class], 0, -2).$this->listMethod($key, $catalogue, $list, self::CATALOGUES[$of])."}\n";
            }
            foreach (array_is_list($catalogue) ? [] : self::FIELDS[$key] ?? [] as $field) {
                $this->files[$class] = substr($this->files[$class], 0, -2).$this->fieldMethod($key, $catalogue, $field)."}\n";
            }
        }
    }

    /**
     * The method of a catalogue's enum that answers whether a value's row carries one mark. A row
     * without the mark reads as not having it (R283).
     *
     * @param  string  $key  The catalogue's key.
     * @param  array<mixed>  $catalogue  Its rows, by value.
     * @param  string  $mark  The mark.
     */
    private function markMethod(string $key, array $catalogue, string $mark): string
    {
        $arms = [];
        foreach ($catalogue as $value => $row) {
            if (is_array($row) && ($row[$mark] ?? false) === true) {
                $arms[] = '            self::'.$this->caseName((string) $value).' => true,';
            }
        }
        $arms[] = '            default => false,';

        return "\n    /**\n     * Whether its row of x-catalogues.{$key} carries the mark {$mark}.\n     */\n"
            ."    public function {$mark}(): bool\n    {\n        return match (\$this) {\n".implode("\n", $arms)."\n        };\n    }\n";
    }

    /**
     * The method of a catalogue's enum that answers a value's list, as cases of another catalogue's enum.
     * A row without the list answers null.
     *
     * @param  string  $key  The catalogue's key.
     * @param  array<mixed>  $catalogue  Its rows, by value.
     * @param  string  $list  The list's field in a row.
     * @param  string  $of  The enum class of the catalogue the list's values are of.
     */
    private function listMethod(string $key, array $catalogue, string $list, string $of): string
    {
        $arms = [];
        foreach ($catalogue as $value => $row) {
            if (is_array($row) && is_array($row[$list] ?? null)) {
                $cases = array_map(fn (mixed $item): string => $of.'::'.$this->caseName(is_scalar($item) ? (string) $item : ''), $row[$list]);
                $arms[] = '            self::'.$this->caseName((string) $value).' => ['.implode(', ', $cases).'],';
            }
        }
        $arms[] = '            default => null,';

        return "\n    /**\n     * Its row's {$list} in x-catalogues.{$key}, as cases of {$of}; null where its row has none.\n     *\n     * @return ?list<{$of}>\n     */\n"
            ."    public function {$list}(): ?array\n    {\n        return match (\$this) {\n".implode("\n", $arms)."\n        };\n    }\n";
    }

    /**
     * The method of a catalogue's enum that answers a value's field as the catalogue gives it: a text as a
     * string, an object or a list as an array. Its type is the shape every row's value shares, or an array of
     * anything where the rows' shapes differ; where a row has no such field it answers null.
     *
     * @param  string  $key  The catalogue's key.
     * @param  array<mixed>  $catalogue  Its rows, by value.
     * @param  string  $field  The field in a row.
     *
     * @throws \LogicException When the field is a text in one row and an array in another.
     */
    private function fieldMethod(string $key, array $catalogue, string $field): string
    {
        $arms = [];
        $shapes = [];
        $missing = false;
        foreach ($catalogue as $value => $row) {
            if (! is_array($row) || ! (is_array($row[$field] ?? null) || is_string($row[$field] ?? null))) {
                $missing = true;

                continue;
            }
            $arms[] = '            self::'.$this->caseName((string) $value).' => '.$this->literal($row[$field]).',';
            $shapes[$this->shape($row[$field])] = true;
        }
        if ($missing) {
            $arms[] = '            default => null,';
        }
        $text = array_keys($shapes) === ['string'];
        if (! $text && isset($shapes['string'])) {
            throw new \LogicException("The field {$field} of x-catalogues.{$key} is a text in one row and not in another.");
        }
        $shape = count($shapes) === 1 ? (string) array_key_first($shapes) : 'array<mixed>';
        $nullable = $missing ? '?' : '';
        $none = $missing ? '; null where its row has none' : '';
        $native = $text ? 'string' : 'array';

        // A return tag that only repeats the native type is left out, as the formatter leaves it out.
        $returnTag = $shape === $native ? '' : "\n     *\n     * @return {$nullable}{$shape}";

        return "\n    /**\n     * Its row's {$field} in x-catalogues.{$key}, as the catalogue gives it{$none}.{$returnTag}\n     */\n"
            ."    public function {$field}(): {$nullable}{$native}\n    {\n        return match (\$this) {\n".implode("\n", $arms)."\n        };\n    }\n";
    }

    /**
     * The text of a table's class: one static method that answers the table's rows as the contract gives
     * them, each with the fields the table keeps, renamed, typed by the shape the rows share.
     *
     * @param  string  $class  The class.
     * @param  array{path: list<string>, method: string, fields: ?array<string, string>, about: string}  $table  The table.
     *
     * @throws \LogicException When the contract holds something other than a list of objects at the table's path.
     */
    private function tableClass(string $class, array $table): string
    {
        $rows = $this->contract;
        foreach ($table['path'] as $step) {
            $rows = is_array($rows) ? ($rows[$step] ?? null) : null;
        }
        // A contract that carries no such table, as one written for some routes alone, answers no rows.
        $rows ??= [];
        if (! is_array($rows) || ! array_is_list($rows)) {
            throw new \LogicException('The contract holds no list at '.implode('.', $table['path']).'.');
        }
        $kept = [];
        foreach ($rows as $row) {
            if (! is_array($row)) {
                throw new \LogicException('A row of '.implode('.', $table['path']).' is not an object.');
            }
            if ($table['fields'] === null) {
                $kept[] = $row;

                continue;
            }
            $fields = [];
            foreach ($table['fields'] as $from => $to) {
                if (array_key_exists($from, $row)) {
                    $fields[$to] = $row[$from];
                }
            }
            $kept[] = $fields;
        }
        $items = array_map(fn (mixed $row): string => '            '.$this->literal($row).',', $kept);

        return $this->head()."/**\n * {$table['about']}\n *\n * ".self::GENERATED."\n */\nfinal class {$class}\n{\n"
            ."    /**\n     * The rows.\n     *\n     * @return list<".$this->mergedShape($kept).">\n     */\n"
            ."    public static function {$table['method']}(): array\n    {\n        return [\n".implode("\n", $items)."\n        ];\n    }\n}\n";
    }

    /**
     * The PHPDoc type every one of some values fits: objects as one array shape whose fields are those of
     * any of them, a field some lack written as optional; lists by the type their items share; an empty
     * array as either; texts and numbers by their type; and anything else as mixed.
     *
     * @param  list<mixed>  $values  The values, as the contract was read.
     */
    private function mergedShape(array $values): string
    {
        $values = array_values(array_filter($values, static fn (mixed $value): bool => $value !== null));
        if ($values === []) {
            return 'mixed';
        }
        // An empty array is an empty object or an empty list, whichever the others are.
        $empty = count(array_filter($values, static fn (mixed $value): bool => $value === []));
        $objects = array_filter($values, static fn (mixed $value): bool => is_array($value) && $value !== [] && ! array_is_list($value));
        $lists = array_filter($values, static fn (mixed $value): bool => is_array($value) && $value !== [] && array_is_list($value));
        if ($empty === count($values)) {
            return 'array<mixed>';
        }
        if ($objects !== [] && count($objects) + $empty === count($values)) {
            $names = [];
            foreach ($objects as $object) {
                foreach (array_keys($object) as $name) {
                    $names[(string) $name] = true;
                }
            }
            $fields = [];
            foreach (array_keys($names) as $name) {
                $present = array_values(array_map(static fn (array $object): mixed => $object[$name], array_filter($objects, static fn (array $object): bool => array_key_exists($name, $object))));
                $label = preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1 ? $name : var_export($name, true);
                $fields[] = $label.(count($present) < count($objects) + $empty ? '?' : '').': '.$this->mergedShape($present);
            }

            return 'array{'.implode(', ', $fields).'}';
        }
        if ($lists !== [] && count($lists) + $empty === count($values)) {
            return 'list<'.$this->mergedShape(array_merge(...array_values($lists))).'>';
        }
        $scalars = array_unique(array_map(fn (mixed $value): string => is_array($value) ? 'mixed' : $this->shape($value), $values));

        return count($scalars) === 1 ? $scalars[0] : 'mixed';
    }

    /**
     * A value of the contract written as a PHP literal: an object as an array keyed by its fields.
     *
     * @param  string|int|float|bool|array<mixed>|null  $value  The value, as the contract was read.
     */
    private function literal(mixed $value): string
    {
        if (! is_array($value)) {
            return $value === null ? 'null' : var_export($value, true);
        }
        $items = [];
        foreach ($value as $name => $item) {
            $items[] = array_is_list($value) ? $this->literal($item) : var_export((string) $name, true).' => '.$this->literal($item);
        }

        return '['.implode(', ', $items).']';
    }

    /**
     * The PHPDoc type of a value of the contract: an object as an array shape, a list by the type its
     * items share, or of anything where they share none or it is empty.
     *
     * @param  string|int|float|bool|array<mixed>|null  $value  The value, as the contract was read.
     */
    private function shape(mixed $value): string
    {
        if (! is_array($value)) {
            return match (true) {
                $value === null => 'null',
                is_bool($value) => 'bool',
                is_int($value) => 'int',
                is_float($value) => 'float',
                default => 'string',
            };
        }
        if (array_is_list($value)) {
            $items = array_unique(array_map($this->shape(...), $value));

            return 'list<'.(count($items) === 1 ? $items[0] : 'mixed').'>';
        }
        $fields = [];
        foreach ($value as $name => $item) {
            $name = (string) $name;
            $fields[] = (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1 ? $name : var_export($name, true)).': '.$this->shape($item);
        }

        return 'array{'.implode(', ', $fields).'}';
    }

    /**
     * The text of an object schema's class.
     *
     * @param  string  $class  The class.
     * @param  array<mixed>  $schema  The schema.
     * @param  bool  $requestSide  Whether a request carries it, so a field may be left out.
     */
    private function objectClass(string $class, array $schema, bool $requestSide): string
    {
        $required = is_array($schema['required'] ?? null) ? $schema['required'] : [];
        $fields = [];
        foreach (is_array($schema['properties']) ? $schema['properties'] : [] as $name => $property) {
            $name = (string) $name;
            $type = $this->type(is_array($property) ? $property : [], $class.ucfirst($this->variable($name)), $requestSide);
            $optional = ! in_array($name, $required, true);
            $fields[] = [
                'name' => $name,
                'variable' => $this->variable($name),
                'type' => $type,
                'optional' => $optional,
                'omittable' => $optional && $requestSide,
                'description' => is_array($property) ? (string) ($property['description'] ?? '') : '',
                'secret' => is_array($property) && $this->carriesSecret($property),
            ];
        }
        if ($requestSide) {
            usort($fields, static fn (array $one, array $other): int => $one['omittable'] <=> $other['omittable']);
        }

        $docs = [];
        $parameters = [];
        $decodes = [];
        $encodes = [];
        foreach ($fields as $field) {
            /** @var ClientType $type */
            $type = $field['type'];
            $native = $type->native;
            $doc = $type->doc;
            if ($field['omittable']) {
                $native = ltrim(str_replace('?', '', $native).($type->nullable && ! str_contains($native, 'null') ? '|null' : ''), '|').'|Omitted';
                $doc .= '|Omitted';
            } elseif ($field['optional'] && ! $type->nullable) {
                $native = str_contains($native, '|') ? $native.'|null' : '?'.$native;
                $doc .= '|null';
            }
            if ($field['description'] !== '' || ! $this->sameType($doc, $native)) {
                $docs[] = '     * @param  '.$doc.'  $'.$field['variable'].($field['description'] !== '' ? '  '.$this->oneLine($field['description']) : '');
            }
            $parameters[] = '        '.($field['secret'] ? '#[\\SensitiveParameter] ' : '').'public '.$native.' $'.$field['variable'].($field['omittable'] ? ' = Omitted::Field' : '').',';
            $key = var_export($field['name'], true);
            if ($field['omittable']) {
                $value = 'array_key_exists('.$key.', $data) ? ('.$type->decodes('$data['.$key.']').') : Omitted::Field';
            } elseif ($field['optional'] && ! $type->nullable) {
                $value = $type->orNull()->decodes('$data['.$key.'] ?? null');
            } elseif ($field['optional']) {
                $value = $type->decodes('$data['.$key.'] ?? null');
            } else {
                $value = $type->decodes('Decode::field($data, '.$key.')');
            }
            $decodes[] = '            '.$field['variable'].': '.$value.',';
            $own = '$this->'.$field['variable'];
            $encoded = ($field['optional'] && ! $field['omittable'] && ! $type->nullable ? $type->orNull() : $type)->encodes($own);
            $encodes[] = $field['omittable']
                ? "        if ({$own} !== Omitted::Field) {\n            \$fields[{$key}] = {$encoded};\n        }"
                : "        \$fields[{$key}] = {$encoded};";
        }

        $description = $this->oneLine((string) ($schema['description'] ?? ''));
        $text = $this->head();
        $text .= "/**\n".($description !== '' ? ' * '.$description."\n *\n" : '').' * '.self::GENERATED."\n */\n";
        $text .= "final readonly class {$class}\n{\n";
        $text .= "    /**\n     * The fields, as the contract names them.\n".($docs === [] ? '' : "     *\n".implode("\n", $docs)."\n")."     */\n";
        $text .= "    public function __construct(\n".implode("\n", $parameters)."\n    ) {}\n\n";
        $text .= "    /**\n     * Read one from a decoded JSON object.\n     *\n     * @param  array<string, mixed>  \$data  The object's fields.\n     *\n     * @throws UnexpectedAnswer When the object is not this schema.\n     */\n";
        $text .= "    public static function fromArray(array \$data): self\n    {\n        return new self(\n".implode("\n", $decodes)."\n        );\n    }\n\n";
        $text .= "    /**\n     * The fields as JSON writes them.\n     *\n     * @return array<string, mixed>\n     */\n";
        $text .= "    public function toArray(): array\n    {\n        \$fields = [];\n".implode("\n", $encodes)."\n\n        return \$fields;\n    }\n}\n";

        return $text;
    }

    /**
     * The text of an enum.
     *
     * @param  string  $class  The enum.
     * @param  list<int|string>  $values  Its values.
     * @param  string  $description  What it is.
     *
     * @throws \LogicException When two values make one case name.
     */
    private function enumFile(string $class, array $values, string $description): string
    {
        $backing = is_int($values[0] ?? '') ? 'int' : 'string';
        $cases = [];
        foreach ($values as $value) {
            $case = $this->caseName((string) $value);
            if (isset($cases[$case])) {
                throw new \LogicException("The enum {$class} would have the case {$case} twice.");
            }
            $cases[$case] = '    case '.$case.' = '.var_export($value, true).';';
        }
        $description = $this->oneLine($description);
        $text = $this->head();
        $text .= "/**\n".($description !== '' ? ' * '.$description."\n *\n" : '').' * '.self::GENERATED."\n */\n";

        return $text."enum {$class}: {$backing}\n{\n".implode("\n", $cases)."\n}\n";
    }

    /**
     * The client class, one method per operation; and the pool's methods, one for each read that is not
     * first-party, kept for {@see pool()}.
     *
     * @throws \LogicException For an operation the client cannot call.
     */
    private function client(): string
    {
        $methods = [];
        foreach ($this->operations() as $operation) {
            $parts = $this->parts($operation);
            $methods[] = $this->method($parts);
            if ($operation['method'] === 'GET' && ! self::isFirstParty($operation)) {
                $this->poolMethods[] = $this->poolMethod($parts);
            }
        }
        $text = $this->head("use Illuminate\\Http\\Client\\Response;\n\n");
        $text .= "/**\n * Every operation of the API, one typed method each. A call answers the operation's success, or the\n * refusal the API answered with.\n *\n * ".self::GENERATED."\n */\n";
        $text .= "final readonly class ApiClient\n{\n    /**\n     * @param  ApiTransport  \$transport  Sends each call.\n     */\n    public function __construct(private ApiTransport \$transport) {}\n\n";
        $text .= implode("\n", $methods);
        $text .= "\n    /**\n     * The refusal an answer that is not a success carries.\n     *\n     * @param  Response  \$response  The answer.\n     *\n     * @throws UnexpectedAnswer When it is not the envelope.\n     */\n";
        $text .= "    private function refusal(Response \$response): Refusal\n    {\n        return Refusal::fromArray(Decode::asObject(\$response->json()));\n    }\n}\n";

        return $text;
    }

    /**
     * The parts of one operation's method that the client and the pool both write: its name, its
     * document's lines, its signature, the lines that build its query and headers, its path, its body,
     * and what it answers when it succeeds.
     *
     * @param  array<string, mixed>  $operation  The operation, with its method, path and every parameter.
     * @return array{id: string, method: string, document: list<string>, signature: string, queryLines: list<string>, headerLines: list<string>, path: string, body: string, returns: string, returnDoc: string, answer: string}
     *
     * @throws \LogicException For an operation the client cannot call.
     */
    private function parts(array $operation): array
    {
        $id = (string) ($operation['operationId'] ?? '');
        $context = ucfirst($id);
        $arguments = [];
        $optionalArguments = [];
        $headerArguments = [];
        $docs = [];
        $headerDocs = [];
        $pathPairs = [];
        $queryLines = [];
        $headerLines = [];
        $body = 'null';
        foreach (is_array($operation['parameters']) ? $operation['parameters'] : [] as $parameter) {
            $parameter = $this->resolveParameter($parameter);
            $name = (string) ($parameter['name'] ?? '');
            $in = (string) ($parameter['in'] ?? '');
            $type = $this->type(is_array($parameter['schema'] ?? null) ? $parameter['schema'] : [], $context.ucfirst($this->variable($name)), true);
            $description = $this->oneLine((string) ($parameter['description'] ?? ''));
            if ($in === 'header') {
                if (in_array(strtolower($name), self::TRANSPORT_HEADERS, true)) {
                    continue;
                }
                $variable = $this->variable($name);
                if (($parameter['required'] ?? false) === true) {
                    // A header the operation is refused without is an argument the call cannot leave out.
                    $headerArguments[] = 'string $'.$variable;
                    $headerDocs[] = ['string', $variable, $description, 'string'];
                    $headerLines[] = '        $headers['.var_export($name, true)."] = \${$variable};";

                    continue;
                }
                $optionalArguments[] = '?string $'.$variable.' = null';
                $docs[] = ['string|null', $variable, $description, '?string'];
                $headerLines[] = "        if (\${$variable} !== null) {\n            \$headers[".var_export($name, true)."] = \${$variable};\n        }";

                continue;
            }
            $variable = $this->variable($name);
            $required = ($parameter['required'] ?? false) === true;
            if ($in === 'path') {
                $arguments[] = $type->native.' $'.$variable;
                $docs[] = [$type->doc, $variable, $description, $type->native];
                $text = $type->encode === '{v}' ? '$'.$variable : $type->encodes('$'.$variable);
                $pathPairs[] = var_export('{'.$name.'}', true).' => rawurlencode((string) '.$text.')';

                continue;
            }
            if ($in !== 'query') {
                throw new \LogicException("{$id}: the client sends no {$in} parameter.");
            }
            $carried = $required ? $type : $type->orNull();
            $declaration = $carried->native.' $'.$variable.($required ? '' : ' = null');
            if ($required) {
                $arguments[] = $declaration;
            } else {
                $optionalArguments[] = $declaration;
            }
            $docs[] = [$carried->doc, $variable, $description, $carried->native];
            $value = $this->queryText($type, '$'.$variable);
            $queryLines[] = $required
                ? '        $query['.var_export($name, true).'] = '.$value.';'
                : "        if (\${$variable} !== null) {\n            \$query[".var_export($name, true).'] = '.$value.";\n        }";
        }
        $requestBody = is_array($operation['requestBody'] ?? null) ? $operation['requestBody'] : null;
        if ($requestBody !== null) {
            $content = is_array($requestBody['content'] ?? null) ? $requestBody['content'] : [];
            $json = $content['application/json']['schema'] ?? null;
            $form = $content[self::FORM]['schema'] ?? null;
            if (is_array($json)) {
                $type = $this->type($json, $context.'Request', true);
                array_splice($arguments, count($pathPairs), 0, [($this->carriesSecret($json) ? '#[\\SensitiveParameter] ' : '').$type->native.' $body']);
                array_splice($docs, count($pathPairs), 0, [[$type->doc, 'body', 'What the operation takes.', $type->native]]);
                $body = $type->encodes('$body');
            } elseif (is_array($form)) {
                // A form's fields, sent as a form: each is text.
                $type = $this->type($form, $context.'Request', true);
                array_splice($arguments, count($pathPairs), 0, [$type->native.' $body']);
                array_splice($docs, count($pathPairs), 0, [[$type->doc, 'body', 'What the operation takes, sent as a form.', $type->native]]);
                $headerLines[] = '        $headers[\'Content-Type\'] = '.var_export(self::FORM, true).';';
                $body = 'http_build_query('.$type->encodes('$body').', \'\', \'&\', PHP_QUERY_RFC1738)';
            } elseif (isset($content[self::FILE])) {
                // A file's bytes, sent as they are: the server decides what they are.
                array_splice($arguments, count($pathPairs), 0, ['string $file']);
                array_splice($docs, count($pathPairs), 0, [['string', 'file', 'The file\'s bytes, sent as they are.', 'string']]);
                $headerLines[] = '        $headers[\'Content-Type\'] = '.var_export(self::FILE, true).';';
                $body = '$file';
            } else {
                array_splice($arguments, count($pathPairs), 0, ['string $body', 'string $contentType']);
                array_splice($docs, count($pathPairs), 0, [['string', 'body', 'The body, sent as it is.', 'string'], ['string', 'contentType', 'What the body is.', 'string']]);
                $headerLines[] = "        \$headers['Content-Type'] = \$contentType;";
                $body = '$body';
            }
        }
        if (self::isFirstParty($operation)) {
            $headerLines[] = '        $headers[ApiTransport::FIRST_PARTY] = \'1\';';
        }
        if (self::isKeyOnly($operation)) {
            $headerLines[] = '        $headers[ApiTransport::KEY_ONLY] = \'1\';';
        }
        [$returns, $returnDoc, $answer] = $this->success($operation, $context);

        $summary = $this->oneLine((string) ($operation['summary'] ?? $id));
        $lines = ['    /**', '     * '.rtrim($summary, '.').'.', '     *', '     * `'.$operation['method'].' '.$operation['path'].'`, '.$this->permissionText($operation).'.', '     *'];
        foreach ([...$docs, ...$headerDocs] as [$doc, $variable, $description, $native]) {
            if ($description !== '' || ! $this->sameType($doc, $native)) {
                $lines[] = '     * @param  '.$doc.'  $'.$variable.($description !== '' ? '  '.$description : '');
            }
        }
        $path = var_export((string) $operation['path'], true);

        return [
            'id' => $id,
            'method' => (string) $operation['method'],
            'document' => $lines,
            'signature' => implode(', ', [...$arguments, ...$headerArguments, ...$optionalArguments]),
            'queryLines' => $queryLines,
            'headerLines' => $headerLines,
            'path' => $pathPairs === [] ? $path : 'strtr('.$path.', ['.implode(', ', $pathPairs).'])',
            'body' => $body,
            'returns' => $returns,
            'returnDoc' => $returnDoc,
            'answer' => $answer,
        ];
    }

    /**
     * One operation's method of the client.
     *
     * @param  array{id: string, method: string, document: list<string>, signature: string, queryLines: list<string>, headerLines: list<string>, path: string, body: string, returns: string, returnDoc: string, answer: string}  $parts  Its parts.
     */
    private function method(array $parts): string
    {
        $lines = array_slice($parts['document'], 0, 5);
        $tags = array_slice($parts['document'], 5);
        if (! $this->sameType($parts['returnDoc'], $parts['returns'])) {
            $tags[] = '     * @return '.$parts['returnDoc'].'|Refusal';
        }
        if ($tags !== []) {
            // The tags stand apart from the text above them and from the throws below.
            array_push($lines, ...$tags);
            $lines[] = '     *';
        }
        $lines[] = '     * @throws UnexpectedAnswer When the answer is not what the contract says.';
        $lines[] = '     */';
        $lines[] = '    public function '.$parts['id'].'('.$parts['signature'].'): '.$parts['returns'].'|Refusal';
        $lines[] = '    {';
        if ($parts['queryLines'] !== []) {
            $lines[] = '        $query = [];';
            $lines[] = implode("\n", $parts['queryLines']);
        }
        if ($parts['headerLines'] !== []) {
            $lines[] = '        $headers = [];';
            $lines[] = implode("\n", $parts['headerLines']);
        }
        $lines[] = '        $response = $this->transport->send('.var_export($parts['method'], true).', '.$parts['path'].', '
            .($parts['queryLines'] === [] ? '[]' : '$query').', '.$parts['body'].', '.($parts['headerLines'] === [] ? '[]' : '$headers').');';
        $lines[] = '        if (! $response->successful()) {';
        $lines[] = '            return $this->refusal($response);';
        $lines[] = '        }';
        $lines[] = '';
        $lines[] = '        return '.$parts['answer'].';';
        $lines[] = '    }';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * One read's method of the pool: the client method's name, arguments and document, building its path,
     * query and headers with the client method's own lines, and giving the call to be sent with others.
     *
     * @param  array{id: string, method: string, document: list<string>, signature: string, queryLines: list<string>, headerLines: list<string>, path: string, body: string, returns: string, returnDoc: string, answer: string}  $parts  The client method's parts.
     *
     * @throws \LogicException For a read that sends a body, which no pooled call carries.
     */
    private function poolMethod(array $parts): string
    {
        if ($parts['body'] !== 'null') {
            throw new \LogicException("{$parts['id']}: a read that sends a body cannot be sent with others.");
        }
        $lines = $parts['document'];
        $lines[] = '     * @return PendingCall<'.$parts['returnDoc'].'>';
        $lines[] = '     */';
        $lines[] = '    public function '.$parts['id'].'('.$parts['signature'].'): PendingCall';
        $lines[] = '    {';
        if ($parts['queryLines'] !== []) {
            $lines[] = '        $query = [];';
            $lines[] = implode("\n", $parts['queryLines']);
        }
        if ($parts['headerLines'] !== []) {
            $lines[] = '        $headers = [];';
            $lines[] = implode("\n", $parts['headerLines']);
        }
        if ($parts['queryLines'] !== [] || $parts['headerLines'] !== []) {
            $lines[] = '';
        }
        $lines[] = '        return $this->waiting[] = new PendingCall('.var_export($parts['id'], true).', '.$parts['path'].', '
            .($parts['queryLines'] === [] ? '[]' : '$query').', '.($parts['headerLines'] === [] ? '[]' : '$headers').',';
        $lines[] = '            static fn (Response $response): '.$parts['returns'].' => '.$parts['answer'].', $this);';
        $lines[] = '    }';
        $lines[] = '';

        return implode("\n", $lines);
    }

    /**
     * Whether a doc type says no more than a native one, so the doc line would be superfluous.
     *
     * @param  string  $doc  The doc type.
     * @param  string  $native  The native type.
     */
    private function sameType(string $doc, string $native): bool
    {
        $parts = static function (string $type): array {
            $alternatives = explode('|', str_starts_with($type, '?') ? substr($type, 1).'|null' : $type);
            sort($alternatives);

            return $alternatives;
        };

        return $parts($doc) === $parts($native);
    }

    /**
     * What a call answers when it succeeds: the native type, the doc type and the expression.
     *
     * @param  array<string, mixed>  $operation  The operation.
     * @param  string  $context  The class name an inner class takes.
     * @return array{0: string, 1: string, 2: string}
     */
    private function success(array $operation, string $context): array
    {
        $responses = is_array($operation['responses'] ?? null) ? $operation['responses'] : [];
        $statuses = array_values(array_filter(array_map('strval', array_keys($responses)), static fn (string $status): bool => $status[0] === '2'));
        sort($statuses);
        $response = $responses[$statuses[0] ?? ''] ?? [];
        $content = is_array($response) && is_array($response['content'] ?? null) ? $response['content'] : [];
        if (is_array($content['application/json']['schema'] ?? null)) {
            $type = $this->type($content['application/json']['schema'], $context.'Answer', false);

            // Decoded with objects kept, so a free-form value inside keeps an object apart from a list.
            return [$type->native, $type->doc, $type->decodes('$response->object()')];
        }
        if (($content['*/*']['schema']['format'] ?? null) === 'binary') {
            return ['FileAnswer', 'FileAnswer', 'FileAnswer::of($response)'];
        }
        if ($content !== []) {
            return ['string', 'string', '$response->body()'];
        }

        return ['true', 'true', 'true'];
    }

    /**
     * How a query value is sent as text.
     *
     * @param  ClientType  $type  Its type.
     * @param  string  $value  Its expression.
     */
    private function queryText(ClientType $type, string $value): string
    {
        return match ($type->native) {
            'string' => $value,
            'bool' => $value.' ? \'true\' : \'false\'',
            'int', 'float' => '(string) '.$value,
            default => ($type->encodedNative === 'string' ? '' : '(string) ').$type->encodes($value),
        };
    }

    /**
     * What an operation asks of a caller, in words: a first-party operation says so, and one that is
     * key-only says that it is called with the frontend's key and no person's token, where any other
     * public operation is public; one built in alone names whom it is built in for.
     *
     * @param  array<string, mixed>  $operation  The operation.
     */
    private function permissionText(array $operation): string
    {
        if (self::isKeyOnly($operation)) {
            return 'first-party only, with the frontend\'s marked key alone and no person\'s token';
        }
        $permission = $operation['x-permission'] ?? null;
        $text = match (true) {
            $permission === null => 'built in for '.self::builtInText($operation),
            $permission === 'public' => 'public',
            default => 'permission '.(is_string($permission) ? $permission : ''),
        };

        return self::isFirstParty($operation) ? 'first-party only, with the frontend\'s marked key, '.$text : $text;
    }

    /**
     * Whether only a first-party frontend may call an operation: the contract marks it `x-firstParty`.
     *
     * @param  array<string, mixed>  $operation  The operation.
     */
    private static function isFirstParty(array $operation): bool
    {
        return ($operation['x-firstParty'] ?? false) === true;
    }

    /**
     * Whether an operation is first-party and called with the frontend's key alone: its permission is
     * `public`, so no person's token goes with it (docs/design.md API-13). An operation built in alone carries
     * no `x-permission` and is called with the person's token, since it is the person's own.
     *
     * @param  array<string, mixed>  $operation  The operation.
     */
    private static function isKeyOnly(array $operation): bool
    {
        return self::isFirstParty($operation) && ($operation['x-permission'] ?? null) === 'public';
    }

    /**
     * Whom an operation built in alone is built in for, in words: its holders, or each path parameter's relationship.
     *
     * @param  array<string, mixed>  $operation  The operation.
     */
    private static function builtInText(array $operation): string
    {
        $builtIn = is_array($operation['x-builtIn'] ?? null) ? $operation['x-builtIn'] : [];
        $names = [];
        foreach (is_array($builtIn['for'] ?? null) ? $builtIn['for'] : [] as $holder) {
            $names[] = is_string($holder) ? $holder : '';
        }
        foreach (is_array($builtIn['forEach'] ?? null) ? $builtIn['forEach'] : [] as $parameter => $relationship) {
            $names[] = (is_string($relationship) ? $relationship : '').' of '.$parameter;
        }

        return $names === [] ? 'nobody' : implode(' and ', $names);
    }

    /**
     * Whether a schema is, or holds anywhere inside it, a field the contract marks `x-secret`, through
     * its references.
     *
     * @param  array<mixed>  $schema  The schema.
     * @param  array<string, true>  $seen  The named schemas already looked into, which a schema that holds itself would reach again.
     */
    private function carriesSecret(array $schema, array $seen = []): bool
    {
        if (($schema['x-secret'] ?? false) === true) {
            return true;
        }
        if (isset($schema['$ref']) && is_string($schema['$ref'])) {
            $name = $this->refName($schema['$ref']);
            if (isset($seen[$name])) {
                return false;
            }
            $seen[$name] = true;
            $schema = $this->schemas()[$name] ?? [];
        }
        $inner = [$schema['items'] ?? null, $schema['additionalProperties'] ?? null];
        foreach (['properties', 'oneOf'] as $word) {
            $inner = [...$inner, ...(is_array($schema[$word] ?? null) ? array_values($schema[$word]) : [])];
        }
        foreach ($inner as $part) {
            if (is_array($part) && $this->carriesSecret($part, $seen)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A parameter, through its reference.
     *
     * @param  array<mixed>|scalar|null  $parameter  It, or a reference to it.
     * @return array<mixed>
     */
    private function resolveParameter(mixed $parameter): array
    {
        if (! is_array($parameter)) {
            return [];
        }
        if (isset($parameter['$ref']) && is_string($parameter['$ref'])) {
            $named = $this->contract['components']['parameters'][$this->refName($parameter['$ref'])] ?? null;

            return is_array($named) ? $named : [];
        }

        return $parameter;
    }

    /**
     * A field's or parameter's name as a PHP variable: `Idempotency-Key` is `idempotencyKey`.
     *
     * @param  string  $name  The name.
     */
    private function variable(string $name): string
    {
        $words = preg_split('/[^A-Za-z0-9]+/', $name, -1, PREG_SPLIT_NO_EMPTY) ?: ['value'];
        $variable = lcfirst(implode('', array_map('ucfirst', $words)));

        return preg_match('/^[0-9]/', $variable) === 1 ? 'value'.$variable : ($variable === 'this' ? 'thisValue' : $variable);
    }

    /**
     * A value's case name: `members.person.view` is `MembersPersonView`, `-name` is `MinusName`.
     *
     * @param  string  $value  The value.
     */
    private function caseName(string $value): string
    {
        $prefix = str_starts_with($value, '-') ? 'Minus' : '';
        $words = preg_split('/[^A-Za-z0-9]+/', $value, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $name = $prefix.implode('', array_map('ucfirst', $words));
        if ($name === '' || preg_match('/^[0-9]/', $name) === 1) {
            $name = 'Value'.$name;
        }

        return strtolower($name) === 'class' ? 'ClassValue' : $name;
    }

    /**
     * Text for a doc comment, on one line and unable to close the comment.
     *
     * @param  string  $text  The text.
     */
    private function oneLine(string $text): string
    {
        return trim(str_replace('*/', '* /', (string) preg_replace('/\s+/', ' ', $text)));
    }

    /**
     * The opening of every file.
     *
     * @param  string  $imports  The file's `use` lines, each ended, and a blank line after.
     */
    private function head(string $imports = ''): string
    {
        return "<?php\n\ndeclare(strict_types=1);\n\nnamespace ".self::NAMESPACE.";\n\n".$imports;
    }

    /**
     * A file written here, with its marker in place.
     *
     * @param  string  $text  The file, with ` * GENERATED` where the marker goes.
     * @param  array<string, string>  $values  Placeholders in it, each to the text it stands for.
     */
    private function fixed(string $text, array $values = []): string
    {
        return strtr(str_replace(' * GENERATED', ' * '.self::GENERATED, $text), $values);
    }

    /**
     * The transport's PHP interface.
     */
    private function transport(): string
    {
        return $this->fixed($this->head("use Illuminate\\Http\\Client\\Response;\n\n").<<<'PHP'
/**
 * How the client reaches the API. The frontend implements it over Laravel's HTTP client: it sends each
 * call to the server's address, and adds the frontend's own key, the person's token when one is signed
 * in, the address it states for the person, and the request id.
 *
 * A call to an operation only a first-party frontend may make carries the marker FIRST_PARTY among its
 * headers, and one made with the frontend's key alone carries KEY_ONLY beside it. Neither is a header to
 * send: the transport takes them off, sends the browser's handle, its device and the frontend's address
 * only on a call marked first-party, and no person's token on one marked key-only. The body may carry a
 * secret a person typed, so it is never logged.
 *
 * GENERATED
 */
interface ApiTransport
{
    /** The marker of a call only a first-party frontend may make, with the value 1. */
    public const string FIRST_PARTY = 'FIRST_PARTY_VALUE';

    /** The marker of a first-party call made with the frontend's key alone, with the value 1. */
    public const string KEY_ONLY = 'KEY_ONLY_VALUE';

    /**
     * Send one call and give back its answer, whatever its status.
     *
     * @param  string  $method  The HTTP method.
     * @param  string  $path  The path, with each id in place.
     * @param  array<string, string>  $query  The query's fields.
     * @param  array<string, mixed>|string|null  $body  A JSON body as its fields, an opaque body as its bytes, or null for none.
     * @param  array<string, string>  $headers  The headers the operation takes, such as Idempotency-Key, and the markers above.
     */
    public function send(string $method, string $path, array $query, #[\SensitiveParameter] array|string|null $body, array $headers): Response;

    /**
     * Send several reads at once and give back each one's answer, whatever its status, under the key it
     * was given. Each is sent as send() sends it alone, with the same headers. A call marked FIRST_PARTY
     * or KEY_ONLY is never among them, since each such answer may replace what the next call sends.
     *
     * @param  array<array-key, PendingCall<mixed>>  $calls  The reads, each under its own key.
     * @return array<array-key, Response> Every key's answer.
     */
    public function sendTogether(array $calls): array;
}

PHP, ['FIRST_PARTY_VALUE' => self::FIRST_PARTY_MARKER, 'KEY_ONLY_VALUE' => self::KEY_ONLY_MARKER]);
    }

    /**
     * The pool: one method for each read that is not first-party, named, taking and documented as the
     * client's own, each giving the call to be sent with others.
     */
    private function pool(): string
    {
        $text = $this->fixed($this->head("use Illuminate\\Http\\Client\\Response;\n\n").<<<'PHP'
/**
 * The reads of the API that may be sent together, one method each, named, taking and documented as the
 * client's method of the same name. A method sends nothing: it adds its call to those waiting and gives
 * the call, whose answer() is what the client's method answers. send() sends every call waiting at once,
 * through ApiTransport::sendTogether(), and an answer() asked of a call not yet sent sends what waits.
 *
 * A write, and a read only a first-party frontend may make, has no method here: each is sent alone, in
 * its order, through the client.
 *
 * GENERATED
 */
final class ApiPool
{
    /** @var list<PendingCall<mixed>> The calls added and not yet sent, in the order added. */
    private array $waiting = [];

    /**
     * @param  ApiTransport  $transport  Sends each round.
     */
    public function __construct(private readonly ApiTransport $transport) {}

    /**
     * Send every call waiting, together, and give each its answer. The calls are taken off the list
     * before they are sent, so a round that threw is not sent again by the next.
     *
     * @throws \LogicException When the transport gives no answer for a call.
     */
    public function send(): void
    {
        $calls = $this->waiting;
        $this->waiting = [];
        if ($calls === []) {
            return;
        }
        $answers = $this->transport->sendTogether($calls);
        foreach ($calls as $key => $call) {
            $call->answered($answers[$key] ?? throw new \LogicException("The transport gave no answer for the call {$call->operationId}."));
        }
    }


PHP);

        return $text.implode("\n", $this->poolMethods)."}\n";
    }

    /**
     * The call the pool gives, waiting to be sent.
     */
    private function pendingCall(): string
    {
        return $this->fixed($this->head("use Illuminate\\Http\\Client\\Response;\n\n").<<<'PHP'
/**
 * One read added to the pool ({@see ApiPool}), waiting to be sent with others. Its answer() is what the
 * client's method of the same name answers: its type, or the refusal the API answered with, and it
 * throws UnexpectedAnswer where the client's would.
 *
 * GENERATED
 *
 * @template TAnswer
 */
final class PendingCall
{
    /** The answer its round gave; null until it is sent. */
    private ?Response $response = null;

    /**
     * @param  string  $operationId  The operation's id.
     * @param  string  $path  The path, with each id in place.
     * @param  array<string, string>  $query  The query's fields.
     * @param  array<string, string>  $headers  The headers the operation takes.
     * @param  \Closure(Response): TAnswer  $read  How a successful answer is read.
     * @param  ApiPool  $pool  The pool it waits in, which sends it when its answer is asked first.
     */
    public function __construct(
        public readonly string $operationId,
        public readonly string $path,
        public readonly array $query,
        public readonly array $headers,
        private readonly \Closure $read,
        private readonly ApiPool $pool,
    ) {}

    /**
     * Keep the answer its round gave. The pool gives it.
     *
     * @param  Response  $response  The answer, whatever its status.
     */
    public function answered(Response $response): void
    {
        $this->response = $response;
    }

    /**
     * The call's answer, as the client's method of the same name gives it. A call not yet sent is sent
     * first, with whatever else waits in its pool.
     *
     * @return TAnswer|Refusal
     *
     * @throws UnexpectedAnswer When the answer is not what the contract says.
     * @throws \LogicException When sending gave it no answer.
     */
    public function answer(): mixed
    {
        if ($this->response === null) {
            $this->pool->send();
        }
        $response = $this->response ?? throw new \LogicException("The call {$this->operationId} was not answered.");
        if (! $response->successful()) {
            return Refusal::fromArray(Decode::asObject($response->json()));
        }

        return ($this->read)($response);
    }
}

PHP);
    }

    /**
     * The table of the reauthentication each operation asks, in the contract's order.
     *
     * @throws \LogicException When an operation declares a reauthentication the contract's catalogue does not hold.
     */
    private function operationReauthentications(): string
    {
        $values = $this->enums['Reauthentication'] ?? [];
        $rows = [];
        foreach ($this->operations() as $operation) {
            $id = (string) ($operation['operationId'] ?? '');
            $reauthentication = (string) ($operation['x-reauthentication'] ?? 'none');
            if (! in_array($reauthentication, $values, true)) {
                throw new \LogicException("{$id}: the reauthentication {$reauthentication} is not in the contract's catalogue reauthentication.");
            }
            $rows[] = '        '.var_export($id, true).' => Reauthentication::'.$this->caseName($reauthentication).',';
        }
        $table = $rows === [] ? '[]' : "[\n".implode("\n", $rows)."\n    ]";

        return $this->fixed($this->head().<<<PHP
/**
 * The reauthentication each operation asks, by its id, as the contract declares it (docs/design.md SEC-59,
 * D200): a screen reads it to know, before an action is sent, whether the action asks a reauthentication.
 *
 * GENERATED
 */
final class OperationReauthentications
{
    /** @var array<string, Reauthentication> The reauthentication of every operation, by its id. */
    private const array REAUTHENTICATIONS = {$table};

    /**
     * The reauthentication an operation asks.
     *
     * @param  string  \$operationId  The operation's id, as the contract names it.
     *
     * @throws \OutOfBoundsException When the contract has no such operation.
     */
    public static function of(string \$operationId): Reauthentication
    {
        return self::REAUTHENTICATIONS[\$operationId] ?? throw new \OutOfBoundsException("The contract has no operation {\$operationId}.");
    }
}

PHP);
    }

    /**
     * The table of what each operation's permission is, in the contract's order: its `x-permission` (a
     * key, `public`, or absent where it is built in alone), its `x-builtIn` (`for`, a list of relationships
     * and built-in holders, or `forEach`, a relationship by path parameter) and its `x-alsoAsks`.
     *
     * @throws \LogicException When an operation names a value its catalogue does not hold.
     */
    private function operationPermissions(): string
    {
        $rows = [];
        foreach ($this->operations() as $operation) {
            $id = (string) ($operation['operationId'] ?? '');
            $permission = $operation['x-permission'] ?? null;
            $public = $permission === 'public';
            $builtIn = is_array($operation['x-builtIn'] ?? null) ? $operation['x-builtIn'] : [];
            $for = [];
            foreach (is_array($builtIn['for'] ?? null) ? $builtIn['for'] : [] as $holder) {
                $for[] = $this->holderCase($id, (string) $holder);
            }
            $forEach = [];
            foreach (is_array($builtIn['forEach'] ?? null) ? $builtIn['forEach'] : [] as $parameter => $relationship) {
                $forEach[] = var_export((string) $parameter, true).' => '.$this->catalogueCase($id, 'Relationship', (string) $relationship);
            }
            $alsoAsks = [];
            foreach (is_array($operation['x-alsoAsks'] ?? null) ? $operation['x-alsoAsks'] : [] as $key) {
                $alsoAsks[] = $this->catalogueCase($id, 'PermissionKey', (string) $key);
            }
            $key = $permission === null || $public ? 'null' : $this->catalogueCase($id, 'PermissionKey', (string) $permission);
            $rows[] = '        '.var_export($id, true).' => [\'permission\' => '.$key.', \'public\' => '.($public ? 'true' : 'false')
                .', \'for\' => ['.implode(', ', $for).'], \'forEach\' => ['.implode(', ', $forEach).'], \'alsoAsks\' => ['.implode(', ', $alsoAsks).']],';
        }
        $table = $rows === [] ? '[]' : "[\n".implode("\n", $rows)."\n    ]";

        return $this->fixed($this->head().<<<PHP
/**
 * What the contract states of each operation's permission, by its id (docs/design.md PRM-1, API-10): the
 * permission it asks for every record (`x-permission`), or that it is public; who it is built in for
 * (`x-builtIn`), beside that permission or, where it names none, alone; and the permissions its own code
 * also asks (`x-alsoAsks`). A screen reads it to draw a control disabled for a person who lacks what the
 * control's operation asks.
 *
 * GENERATED
 */
final class OperationPermissions
{
    /**
     * @var array<string, array{permission: ?PermissionKey, public: bool, for: list<Relationship|BuiltInHolder>, forEach: array<string, Relationship>, alsoAsks: list<PermissionKey>}> What every operation declares, by its id.
     */
    private const array OPERATIONS = {$table};

    /**
     * The permission an operation asks for every record. All permissions is `PermissionKey::SystemGlobalAdmin`.
     *
     * @param  string  \$operationId  The operation's id, as the contract names it.
     * @return ?PermissionKey Null where the operation is public, or built in alone for the people `builtInFor()` or `builtInForEach()` name.
     *
     * @throws \OutOfBoundsException When the contract has no such operation.
     */
    public static function permission(string \$operationId): ?PermissionKey
    {
        return self::entry(\$operationId)['permission'];
    }

    /**
     * Whether an operation is public: any caller may call it, with or without a person's token.
     *
     * @param  string  \$operationId  The operation's id, as the contract names it.
     *
     * @throws \OutOfBoundsException When the contract has no such operation.
     */
    public static function isPublic(string \$operationId): bool
    {
        return self::entry(\$operationId)['public'];
    }

    /**
     * Whether an operation asks All permissions.
     *
     * @param  string  \$operationId  The operation's id, as the contract names it.
     *
     * @throws \OutOfBoundsException When the contract has no such operation.
     */
    public static function asksAllPermissions(string \$operationId): bool
    {
        return self::entry(\$operationId)['permission'] === PermissionKey::SystemGlobalAdmin;
    }

    /**
     * Whether an operation is built in alone: it asks no permission a role, a certification or a key is
     * given, and only the people `builtInFor()` or `builtInForEach()` name are answered. Where it is built
     * in and this is false, those people are answered beside the holders of `permission()`.
     *
     * @param  string  \$operationId  The operation's id, as the contract names it.
     *
     * @throws \OutOfBoundsException When the contract has no such operation.
     */
    public static function isBuiltInOnly(string \$operationId): bool
    {
        \$entry = self::entry(\$operationId);

        return \$entry['permission'] === null && ! \$entry['public'];
    }

    /**
     * The people an operation is built in for, any one of whom is answered (`x-builtIn.for`).
     *
     * @param  string  \$operationId  The operation's id, as the contract names it.
     * @return list<Relationship|BuiltInHolder> Empty where it is built in for nobody, or by record.
     *
     * @throws \OutOfBoundsException When the contract has no such operation.
     */
    public static function builtInFor(string \$operationId): array
    {
        return self::entry(\$operationId)['for'];
    }

    /**
     * The relationship a caller must stand in to each record of an operation's path, all at once
     * (`x-builtIn.forEach`).
     *
     * @param  string  \$operationId  The operation's id, as the contract names it.
     * @return array<string, Relationship> By path parameter; empty where it is not built in by record.
     *
     * @throws \OutOfBoundsException When the contract has no such operation.
     */
    public static function builtInForEach(string \$operationId): array
    {
        return self::entry(\$operationId)['forEach'];
    }

    /**
     * The permissions an operation's own code also asks, beside its own (`x-alsoAsks`).
     *
     * @param  string  \$operationId  The operation's id, as the contract names it.
     * @return list<PermissionKey>
     *
     * @throws \OutOfBoundsException When the contract has no such operation.
     */
    public static function alsoAsks(string \$operationId): array
    {
        return self::entry(\$operationId)['alsoAsks'];
    }

    /**
     * An operation's row.
     *
     * @param  string  \$operationId  The operation's id, as the contract names it.
     * @return array{permission: ?PermissionKey, public: bool, for: list<Relationship|BuiltInHolder>, forEach: array<string, Relationship>, alsoAsks: list<PermissionKey>}
     *
     * @throws \OutOfBoundsException When the contract has no such operation.
     */
    private static function entry(string \$operationId): array
    {
        return self::OPERATIONS[\$operationId] ?? throw new \OutOfBoundsException("The contract has no operation {\$operationId}.");
    }
}

PHP);
    }

    /**
     * A built-in holder of `x-builtIn.for` as a case: a relationship, or a holder that is not one
     * (`signedIn`, `goodStanding`).
     *
     * @param  string  $id  The operation's id.
     * @param  string  $holder  The holder.
     *
     * @throws \LogicException When neither catalogue holds it.
     */
    private function holderCase(string $id, string $holder): string
    {
        return in_array($holder, $this->enums['BuiltInHolder'] ?? [], true)
            ? $this->catalogueCase($id, 'BuiltInHolder', $holder)
            : $this->catalogueCase($id, 'Relationship', $holder);
    }

    /**
     * A value of a catalogue as its enum's case.
     *
     * @param  string  $id  The operation's id.
     * @param  string  $enum  The catalogue's enum class.
     * @param  string  $value  The value.
     *
     * @throws \LogicException When the catalogue does not hold it.
     */
    private function catalogueCase(string $id, string $enum, string $value): string
    {
        if (! in_array($value, $this->enums[$enum] ?? [], true)) {
            throw new \LogicException("{$id}: {$value} is not in the contract's catalogue of {$enum}.");
        }

        return $enum.'::'.$this->caseName($value);
    }

    /**
     * The marker of a request field left out.
     */
    private function omitted(): string
    {
        return $this->fixed($this->head().<<<'PHP'
/**
 * A field of a request that is left out, which is not the same as one given as null: a change sends
 * only the fields it gives.
 *
 * GENERATED
 */
enum Omitted
{
    case Field;
}

PHP);
    }

    /**
     * A stored file as an answer.
     */
    private function fileResponse(): string
    {
        return $this->fixed($this->head("use Illuminate\\Http\\Client\\Response;\n\n").<<<'PHP'
/**
 * A file the API answered with: its bytes, the type they are and the name it is saved under. The server
 * sends it as an attachment that must not be stored and must never be shown as a page, so a frontend
 * that hands it on says the same.
 *
 * GENERATED
 */
final readonly class FileAnswer
{
    /**
     * @param  string  $bytes  The file's bytes.
     * @param  string  $mediaType  The type the server says they are.
     * @param  string  $disposition  How it is to be saved: always an attachment, with its name.
     */
    public function __construct(
        public string $bytes,
        public string $mediaType,
        public string $disposition,
    ) {}

    /**
     * The file an answer carries.
     *
     * @param  Response  $response  The answer.
     *
     * @throws UnexpectedAnswer When it does not say what it is or that it is an attachment.
     */
    public static function of(Response $response): self
    {
        $type = $response->header('Content-Type');
        $disposition = $response->header('Content-Disposition');
        if ($type === '' || ! str_starts_with($disposition, 'attachment')) {
            throw new UnexpectedAnswer('A file answer says what it is and that it is an attachment.');
        }

        return new self($response->body(), $type, $disposition);
    }
}

PHP);
    }

    /**
     * The failure of an answer that is not what the contract says.
     */
    private function unexpectedResponse(): string
    {
        return $this->fixed($this->head().<<<'PHP'
/**
 * An answer that is not what the contract says: a field missing or of another type. It is a fault in the
 * server or in a client generated from another contract, never a refusal.
 *
 * GENERATED
 */
final class UnexpectedAnswer extends \RuntimeException {}

PHP);
    }

    /**
     * The decoding helpers.
     */
    private function decoder(): string
    {
        return $this->fixed($this->head().<<<'PHP'
/**
 * Turns a decoded JSON value into a typed one, or fails with {@see UnexpectedAnswer}.
 *
 * GENERATED
 */
final class Decode
{
    /**
     * A field that must be there.
     *
     * @param  array<string, mixed>  $data  The object's fields.
     * @param  string  $field  The field.
     * @return string|int|float|bool|array<mixed>|null
     *
     * @throws UnexpectedAnswer When it is not there.
     */
    public static function field(array $data, string $field): mixed
    {
        if (! array_key_exists($field, $data)) {
            throw new UnexpectedAnswer("The answer has no {$field}.");
        }

        return $data[$field];
    }

    /**
     * Text.
     *
     * @param  string|int|float|bool|array<mixed>|null  $value  A decoded JSON value.
     *
     * @throws UnexpectedAnswer When it is not text.
     */
    public static function asString(mixed $value): string
    {
        return is_string($value) ? $value : throw new UnexpectedAnswer('A value is '.get_debug_type($value).' where text belongs.');
    }

    /**
     * A whole number.
     *
     * @param  string|int|float|bool|array<mixed>|null  $value  A decoded JSON value.
     *
     * @throws UnexpectedAnswer When it is not a whole number.
     */
    public static function asInt(mixed $value): int
    {
        return is_int($value) ? $value : throw new UnexpectedAnswer('A value is '.get_debug_type($value).' where a whole number belongs.');
    }

    /**
     * A number.
     *
     * @param  string|int|float|bool|array<mixed>|null  $value  A decoded JSON value.
     *
     * @throws UnexpectedAnswer When it is not a number.
     */
    public static function asFloat(mixed $value): float
    {
        return is_int($value) || is_float($value) ? (float) $value : throw new UnexpectedAnswer('A value is '.get_debug_type($value).' where a number belongs.');
    }

    /**
     * True or false.
     *
     * @param  string|int|float|bool|array<mixed>|null  $value  A decoded JSON value.
     *
     * @throws UnexpectedAnswer When it is not a boolean.
     */
    public static function asBool(mixed $value): bool
    {
        return is_bool($value) ? $value : throw new UnexpectedAnswer('A value is '.get_debug_type($value).' where true or false belongs.');
    }

    /**
     * One of an enum's values, as its case.
     *
     * @template TCase of \BackedEnum
     *
     * @param  class-string<TCase>  $enum  The enum.
     * @param  string|int  $value  The value.
     * @return TCase
     *
     * @throws UnexpectedAnswer When it is not one of the enum's values.
     */
    public static function case(string $enum, string|int $value): \BackedEnum
    {
        return $enum::tryFrom($value) ?? throw new UnexpectedAnswer('The value '.var_export($value, true).' is not one of '.$enum.'.');
    }

    /**
     * One of an enum's values as its case, or a value the client does not know as it is: an answer's
     * list of values may grow within a version.
     *
     * @template TCase of \BackedEnum
     * @template TValue of string|int
     *
     * @param  class-string<TCase>  $enum  The enum.
     * @param  TValue  $value  The value.
     * @return TCase|TValue
     */
    public static function caseOrValue(string $enum, string|int $value): \BackedEnum|string|int
    {
        return $enum::tryFrom($value) ?? $value;
    }

    /**
     * Text, a number or a boolean.
     *
     * @param  string|int|float|bool|array<mixed>|null  $value  A decoded JSON value.
     *
     * @throws UnexpectedAnswer When it is none of them.
     */
    public static function asScalar(mixed $value): string|int|float|bool
    {
        return is_scalar($value) ? $value : throw new UnexpectedAnswer('A value is '.get_debug_type($value).' where a plain value belongs.');
    }

    /**
     * Any JSON value.
     *
     * @param  string|int|float|bool|array<mixed>|null  $value  A decoded JSON value.
     * @return string|int|float|bool|array<mixed>|null
     *
     * @throws UnexpectedAnswer When it is not one JSON could carry.
     */
    public static function asValue(mixed $value): string|int|float|bool|array|null
    {
        return $value === null || is_scalar($value) || is_array($value) ? $value : throw new UnexpectedAnswer('A value is '.get_debug_type($value).'.');
    }

    /**
     * Any JSON value as JSON's own tree: each object a \stdClass and each list a list, as an answer
     * decoded with objects kept gives it, so an empty object or one keyed by numbers stays an object.
     *
     * @param  string|int|float|bool|array<mixed>|\stdClass|null  $value  A JSON value decoded with objects kept.
     * @return string|int|float|bool|list<mixed>|\stdClass|null
     *
     * @throws UnexpectedAnswer When it is not one JSON could carry.
     */
    public static function asTree(mixed $value): string|int|float|bool|array|\stdClass|null
    {
        if ($value === null || is_scalar($value) || $value instanceof \stdClass) {
            return $value;
        }
        if (is_array($value) && array_is_list($value)) {
            return $value;
        }

        throw new UnexpectedAnswer('A value is '.get_debug_type($value).' where JSON decoded with its objects kept belongs.');
    }

    /**
     * A free-form JSON object, as a \stdClass.
     *
     * @param  string|int|float|bool|array<mixed>|\stdClass|null  $value  A JSON value decoded with objects kept.
     *
     * @throws UnexpectedAnswer When it is not an object.
     */
    public static function asTreeObject(mixed $value): \stdClass
    {
        return $value instanceof \stdClass ? $value : throw new UnexpectedAnswer('A value is '.get_debug_type($value).' where an object belongs.');
    }

    /**
     * A moment, written in ISO 8601.
     *
     * @param  string|int|float|bool|array<mixed>|null  $value  A decoded JSON value.
     *
     * @throws UnexpectedAnswer When it is not a moment.
     */
    public static function asMoment(mixed $value): \DateTimeImmutable
    {
        $moment = is_string($value) ? \DateTimeImmutable::createFromFormat(\DateTimeInterface::RFC3339, str_replace('Z', '+00:00', $value)) : false;

        return $moment instanceof \DateTimeImmutable ? $moment : throw new UnexpectedAnswer('A value is not a moment in ISO 8601.');
    }

    /**
     * A moment as the API writes one: UTC, to the second.
     *
     * @param  \DateTimeInterface  $moment  The moment.
     */
    public static function moment(\DateTimeInterface $moment): string
    {
        return \DateTimeImmutable::createFromInterface($moment)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
    }

    /**
     * An object's fields, from an object decoded with objects kept or as an array of its fields.
     *
     * @param  string|int|float|bool|array<mixed>|\stdClass|null  $value  A decoded JSON value.
     * @return array<string, mixed>
     *
     * @throws UnexpectedAnswer When it is not an object.
     */
    public static function asObject(mixed $value): array
    {
        if ($value instanceof \stdClass) {
            /** @var array<string, mixed> $fields */
            $fields = get_object_vars($value);

            return $fields;
        }
        if (! is_array($value) || ($value !== [] && array_is_list($value))) {
            throw new UnexpectedAnswer('A value is '.get_debug_type($value).' where an object belongs.');
        }

        /** @var array<string, mixed> $value */
        return $value;
    }

    /**
     * A list's items.
     *
     * @param  string|int|float|bool|array<mixed>|null  $value  A decoded JSON value.
     * @return list<mixed>
     *
     * @throws UnexpectedAnswer When it is not a list.
     */
    public static function asList(mixed $value): array
    {
        return is_array($value) && array_is_list($value) ? $value : throw new UnexpectedAnswer('A value is '.get_debug_type($value).' where a list belongs.');
    }
}

PHP);
    }
}
