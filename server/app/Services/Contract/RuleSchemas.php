<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Http\Requests\ApiRequest;
use App\Support\Contract\ContractError;
use App\Support\Contract\DeclaresSchema;
use App\Support\Contract\Describes;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use App\Support\Contract\OpaqueBodyRequest;
use App\Support\Contract\QueryBoolean;
use App\Support\Contract\SchemaRegistry;
use Illuminate\Validation\Rules\Enum;

/**
 * The schemas of an operation's input, from its form request's rules (docs/design.md API-1, SEC-17):
 * the query parameters of a GET or DELETE, or the JSON body of a POST, PUT or PATCH.
 *
 * Each field's rules are translated one by one, and a rule without a translation stops the generator
 * with the field and the rule, so the contract never says less than the validator checks.
 *
 * - Presence: `required`, `present` (there, though it may be empty), `sometimes`, `nullable`; `bail`
 *   says nothing a caller sees. Both `required` and `present` are a required field. Laravel reads
 *   `required` on a named child as required whatever its parent, so it is taken only where the parent
 *   is surely there; under a parent that may be left out or null, a field that must be there whenever
 *   its parent is says `required_with:<its parent>`, and the parent says `min:1`, since an empty parent
 *   would pass it. `present_with:<its parent>` is the same for a field that must be there and may be
 *   null.
 * - Type: exactly one of `string`, `integer`, `numeric`, `boolean` (in a body; a query's is
 *   {@see QueryBoolean}, since the rule refuses the text `true`), `list` (items under `field.*`), or
 *   `array` (named fields under `field.name`, or values under `field.*`, which make a map), or an enum
 *   rule (`Rule::enum(Standing::class)`), or a rule object that {@see DeclaresSchema}.
 * - Bounds: `min`, `max`, `between`, `size`, read as lengths, numbers, items or fields by the type. A
 *   body that must carry some of its fields says so with {@see MinimumFields} on the form request.
 * - Values: `in` (and `Rule::in`), `email`, `url`, `regex:/.../` without flags, `distinct` on a list's
 *   items and nowhere else, `date_format:Y-m-d` (a day) and the ISO 8601 formats of a moment. Each but
 *   `distinct` is kept by text alone, so it names the type where no other rule does.
 * - Words: what a field means, which no rule can say, is {@see Describes} on the form request, for a
 *   field at the top of the query or the body, or for the body as a whole.
 * - Names: an object the request names with {@see NamedInput} is written once as a named schema, and
 *   referred to wherever an operation takes it.
 */
final readonly class RuleSchemas
{
    /** The date formats with a translation, to the contract's format: a day, or a moment in ISO 8601. */
    private const array DATE_FORMATS = [
        'Y-m-d' => 'date',
        'Y-m-d\TH:i:s\Z' => 'date-time',
        'Y-m-d\TH:i:sP' => 'date-time',
        'Y-m-d\TH:i:sp' => 'date-time',
        'Y-m-d\TH:i:s.uP' => 'date-time',
        'Y-m-d\TH:i:s.up' => 'date-time',
        'Y-m-d\TH:i:s.vP' => 'date-time',
        'Y-m-d\TH:i:s.vp' => 'date-time',
    ];

    /** The rules that name a field's type, to the contract's type. */
    private const array TYPES = ['string' => 'string', 'integer' => 'integer', 'numeric' => 'number', 'boolean' => 'boolean', 'list' => 'array', 'array' => 'object'];

    /**
     * @param  TypeSchemas  $types  Writes an enum's schema.
     */
    public function __construct(private TypeSchemas $types) {}

    /**
     * An operation's input.
     *
     * @param  ?class-string<ApiRequest>  $request  Its form request; null when it takes none.
     * @param  string  $method  Its HTTP method.
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @return array{query: list<array{name: string, required: bool, description?: string, schema: array<string, mixed>}>, body: ?array{required: bool, properties: array<string, array<string, mixed>>, names: list<string>, minProperties?: int, description?: string}, opaque: bool}
     *                                                                                                                                                                                                                                                                                  The query parameters, or the body's fields (with the names of those required), and whether the body is opaque.
     *
     * @throws ContractError When a rule has no translation.
     */
    public function input(?string $request, string $method, SchemaRegistry $registry): array
    {
        if ($request === null) {
            return ['query' => [], 'body' => null, 'opaque' => false];
        }
        $opaque = is_a($request, OpaqueBodyRequest::class, true);
        $rules = $this->rulesOf($request);
        foreach (array_keys(self::inputNames($request)) as $named) {
            if (! array_key_exists($named, $rules)) {
                throw new ContractError(["{$request}: NamedInput names {$named}, which its rules do not declare"]);
            }
        }
        $tree = $this->tree($rules, $request);
        $isQuery = in_array($method, ['GET', 'HEAD', 'DELETE'], true);
        $fields = [];
        $required = [];
        $problems = [];
        foreach ($tree as $field => $node) {
            try {
                $read = $this->field($node, $request, (string) $field, $registry);
            } catch (ContractError $error) {
                $problems = [...$problems, ...$error->problems];

                continue;
            }
            if ($read['distinct']) {
                $problems[] = "{$request} field {$field}: distinct has a translation only on the items of a list";
            }
            if ($isQuery && $read['plainBoolean']) {
                $problems[] = "{$request} field {$field}: the boolean rule refuses the text true and false that a query carries; a query's boolean is ".QueryBoolean::class;
            }
            $fields[$field] = $read['schema'];
            if ($read['required']) {
                $required[] = (string) $field;
            }
        }
        $least = $this->leastFields($request, count($fields), $isQuery || $opaque);
        [$words, $bodyWords, $misplaced] = $this->descriptions($request, array_map('strval', array_keys($fields)), $isQuery || $opaque || $fields === []);
        $problems = [...$problems, ...$misplaced];
        if ($problems !== []) {
            throw new ContractError($problems);
        }
        if ($isQuery) {
            $query = [];
            foreach ($fields as $field => $schema) {
                if (in_array($schema['type'] ?? null, ['object', 'array'], true)) {
                    throw new ContractError(["{$request} field {$field}: a query takes no list and no nested field"]);
                }
                $parameter = ['name' => (string) $field, 'required' => in_array((string) $field, $required, true)];
                if (isset($words[$field])) {
                    $parameter['description'] = $words[$field];
                }
                $query[] = [...$parameter, 'schema' => $schema];
            }

            return ['query' => $query, 'body' => null, 'opaque' => false];
        }
        if ($opaque && $fields !== []) {
            throw new ContractError(["{$request}: an opaque body declares no fields"]);
        }
        if ($fields === []) {
            return ['query' => [], 'body' => null, 'opaque' => $opaque];
        }
        foreach ($words as $field => $text) {
            $fields[$field]['description'] = $text;
        }
        $body = ['required' => true, 'properties' => $fields, 'names' => $required];
        if ($least !== null && $least > count($required)) {
            $body['minProperties'] = $least;
        }
        if ($bodyWords !== null) {
            $body['description'] = $bodyWords;
        }

        return ['query' => [], 'body' => $body, 'opaque' => false];
    }

    /**
     * A form request's rules, read from one made with no request behind it.
     *
     * @param  class-string<ApiRequest>  $request  The form request.
     * @return array<string, mixed>
     *
     * @throws ContractError When its rules cannot be read that way.
     */
    private function rulesOf(string $request): array
    {
        try {
            return (new \ReflectionClass($request))->newInstance()->rules();
        } catch (\Throwable $exception) {
            throw new ContractError(["{$request}: its rules cannot be read without a request: ".$exception->getMessage()]);
        }
    }

    /**
     * What the form request says its fields mean ({@see Describes}), each said once and of a field its
     * rules declare.
     *
     * @param  class-string<ApiRequest>  $request  The form request.
     * @param  list<string>  $fields  The fields at the top of its query or body.
     * @param  bool  $noBody  Whether there is no JSON body to describe as a whole: a query, an opaque body or none.
     * @return array{0: array<string, string>, 1: ?string, 2: list<string>} The words by field, the body's own,
     *                                                                      and a problem for each description out of place.
     */
    private function descriptions(string $request, array $fields, bool $noBody): array
    {
        $words = [];
        $bodyWords = null;
        $problems = [];
        foreach ((new \ReflectionClass($request))->getAttributes(Describes::class) as $attribute) {
            $described = $attribute->newInstance();
            if (trim($described->text) === '') {
                $problems[] = "{$request}: a description says nothing";
            } elseif ($described->field === null && ($noBody || $bodyWords !== null)) {
                $problems[] = "{$request}: a description of the body as a whole is said once, of a JSON body with fields";
            } elseif ($described->field === null) {
                $bodyWords = $described->text;
            } elseif (! in_array($described->field, $fields, true)) {
                $problems[] = "{$request}: a description names {$described->field}, which is not a field its rules declare at the top of the input";
            } elseif (isset($words[$described->field])) {
                $problems[] = "{$request}: the field {$described->field} is described twice";
            } else {
                $words[$described->field] = $described->text;
            }
        }

        return [$words, $bodyWords, $problems];
    }

    /**
     * The least number of fields a body declares it must carry, if it declares one.
     *
     * @param  class-string<ApiRequest>  $request  The form request.
     * @param  int  $fields  How many fields the body has.
     * @param  bool  $noBody  Whether the input is a query or an opaque body, which cannot declare one.
     *
     * @throws ContractError When it is declared where it cannot hold.
     */
    private function leastFields(string $request, int $fields, bool $noBody): ?int
    {
        $attributes = (new \ReflectionClass($request))->getAttributes(MinimumFields::class);
        if ($attributes === []) {
            return null;
        }
        $least = $attributes[0]->newInstance()->least;
        if ($noBody || $least < 1 || $least > $fields) {
            throw new ContractError(["{$request}: MinimumFields({$least}) is declared on a JSON body of at least that many fields, and on nothing else"]);
        }

        return $least;
    }

    /**
     * The rules as a tree of fields: each with its own rules and its children by name, `*` for items.
     *
     * @param  array<string, mixed>  $rules  The form request's rules.
     * @param  string  $request  The form request, for an error.
     * @return array<string, array{rules: list<mixed>, children: array<string, mixed>}>
     *
     * @throws ContractError When a field's parent has no rules of its own.
     */
    private function tree(array $rules, string $request): array
    {
        $tree = [];
        foreach ($rules as $key => $fieldRules) {
            $segments = explode('.', (string) $key);
            $node = &$tree;
            $last = count($segments) - 1;
            foreach ($segments as $index => $segment) {
                if (! isset($node[$segment])) {
                    if ($index < $last) {
                        throw new ContractError(["{$request} field {$key}: its parent ".implode('.', array_slice($segments, 0, $index + 1)).' declares no rules of its own']);
                    }
                    $node[$segment] = ['rules' => [], 'children' => []];
                }
                if ($index === $last) {
                    $node[$segment]['rules'] = is_string($fieldRules) ? explode('|', $fieldRules) : array_values(is_array($fieldRules) ? $fieldRules : [$fieldRules]);
                } else {
                    $node = &$node[$segment]['children'];
                }
            }
            unset($node);
        }

        /** @var array<string, array{rules: list<mixed>, children: array<string, mixed>}> $tree */
        return $tree;
    }

    /**
     * One field: its schema, whether it is required where it stands, whether it is required only inside
     * its parent (`required_with:<parent>`), whether its values are distinct (`distinct`, which only a
     * list's items may carry), and whether its type is the plain `boolean` rule.
     *
     * Laravel reads `required` on a field under a named parent as required whatever the parent: a
     * request that leaves the parent out is refused on the child. So `required` there is written as such
     * only when the parent is surely there; under a parent that may be left out or null, the field that
     * must be there when its parent is says `required_with:<parent>`.
     *
     * @param  array{rules: list<mixed>, children: array<string, mixed>}  $node  The field.
     * @param  class-string<ApiRequest>  $request  The form request, whose names it may carry, and for an error.
     * @param  string  $path  The field's key as the rules write it, such as `place.room` or `labels.*`.
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @param  bool  $parentPresent  Whether the field's parent is surely there whenever the field is checked.
     * @return array{schema: array<string, mixed>, required: bool, requiredInParent: bool, distinct: bool, plainBoolean: bool}
     *
     * @throws ContractError When a rule has no translation.
     */
    private function field(array $node, string $request, string $path, SchemaRegistry $registry, bool $parentPresent = true): array
    {
        $where = "{$request} field {$path}";
        $type = null;
        $schema = [];
        $required = false;
        $requiredWith = null;
        $nullable = false;
        $bounds = [];
        $declared = null;
        $distinct = false;
        $plainBoolean = false;
        foreach ($node['rules'] as $rule) {
            if ($rule instanceof Enum) {
                $declared = $this->enumRule($rule, $registry, $where);

                continue;
            }
            if ($rule instanceof DeclaresSchema) {
                $declared = $rule->contractSchema();

                continue;
            }
            if ($rule instanceof \Stringable) {
                $rule = (string) $rule;
            }
            if (! is_string($rule)) {
                throw new ContractError(["{$where}: a rule of type ".get_debug_type($rule).' has no translation into the contract']);
            }
            [$name, $parameters] = array_pad(explode(':', $rule, 2), 2, '');
            match (true) {
                in_array($name, ['required', 'present'], true) => $required = true,
                in_array($name, ['required_with', 'present_with'], true) => $requiredWith = $parameters,
                $name === 'nullable' => $nullable = true,
                in_array($name, ['sometimes', 'bail'], true) => null,
                isset(self::TYPES[$name]) => [$type, $plainBoolean] = [$this->onlyType($type, self::TYPES[$name], $where), $plainBoolean || $name === 'boolean'],
                in_array($name, ['min', 'max', 'size', 'between'], true) => $bounds[] = [$name, $parameters],
                $name === 'in' => $schema['enum'] = self::values($parameters),
                $name === 'email' => $schema['format'] = 'email',
                $name === 'url' => $schema['format'] = 'uri',
                $name === 'date_format' => $schema['format'] = $this->dateFormat($parameters, $where),
                $name === 'regex' => $schema['pattern'] = $this->pattern($parameters, $where),
                $name === 'distinct' => $distinct = true,
                default => throw new ContractError(["{$where}: the rule {$name} has no translation into the contract"]),
            };
        }
        if ($requiredWith !== null) {
            $this->checkRequiredWith($requiredWith, $required, $path, $where);
        }
        if ($declared !== null) {
            if ($type !== null && $type !== 'string' && $type !== ($declared['type'] ?? null)) {
                throw new ContractError(["{$where}: its type and its enum disagree"]);
            }
            $schema = [...$declared, ...$schema];
        } elseif ($type === null && (isset($schema['format']) || isset($schema['pattern']) || isset($schema['enum']))) {
            // A format, a pattern or a list of text values is kept by text alone.
            $schema = ['type' => 'string', ...$schema];
        } elseif ($type === null) {
            throw new ContractError(["{$where}: no rule names its type"]);
        } else {
            $schema = ['type' => $type, ...$schema];
        }
        $isItem = str_ends_with($path, '*');
        $present = ! $nullable && ($isItem || $required || ($requiredWith !== null && $parentPresent));
        [$schema, $onlyWithParent] = $this->shape($schema, $node['children'], $request, $path, $registry, $present);
        if (isset($schema['enum']) && ($schema['type'] ?? null) === 'integer') {
            $schema['enum'] = array_map(static fn (string $value): int => (int) $value, $schema['enum']);
        }
        foreach ($bounds as [$name, $parameters]) {
            $schema = $this->bound($schema, $name, $parameters, $where);
        }
        if ($onlyWithParent && ! $required && ($schema['minProperties'] ?? 0) < 1) {
            throw new ContractError(["{$where}: its fields that say required_with:{$path} are not required in an empty {$path}, which is then accepted; give {$path} min:1"]);
        }
        if (isset($schema['minProperties']) && is_array($schema['required'] ?? null) && $schema['minProperties'] <= count($schema['required'])) {
            // The fields it requires already say it has at least that many.
            unset($schema['minProperties']);
        }
        $name = self::inputNames($request)[$path] ?? null;
        if ($name !== null) {
            $schema = $this->named($name, $schema, $where, $registry);
        }
        if ($nullable) {
            $schema = TypeSchemas::nullable($schema);
        }

        return ['schema' => $schema, 'required' => $required, 'requiredInParent' => $requiredWith !== null, 'distinct' => $distinct, 'plainBoolean' => $plainBoolean];
    }

    /**
     * The schemas a form request names ({@see NamedInput}), by the field's key.
     *
     * @param  class-string<ApiRequest>  $request  The form request.
     * @return array<string, string>
     */
    private static function inputNames(string $request): array
    {
        $names = [];
        foreach ((new \ReflectionClass($request))->getAttributes(NamedInput::class) as $attribute) {
            $named = $attribute->newInstance();
            $names[$named->field] = $named->schema;
        }

        return $names;
    }

    /**
     * A reference to an object written as a named schema: the same object under one name is written
     * once, and another object under that name stops the generator.
     *
     * @param  string  $name  The schema's name.
     * @param  array<string, mixed>  $schema  The object's schema.
     * @param  string  $where  The field, for an error.
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @return array<string, mixed>
     *
     * @throws ContractError When the field is not an object of named fields, or the name is another's.
     */
    private function named(string $name, array $schema, string $where, SchemaRegistry $registry): array
    {
        if (($schema['type'] ?? null) !== 'object' || ! isset($schema['properties'])) {
            throw new ContractError(["{$where}: NamedInput names an object of named fields, and nothing else"]);
        }
        try {
            return $registry->reference($name, 'an input object '.json_encode($schema, JSON_UNESCAPED_SLASHES), static fn (): array => $schema);
        } catch (ContractError) {
            throw new ContractError(["{$where}: the schema {$name} is already another object's"]);
        }
    }

    /**
     * Check that `required_with` names the field's own parent, its one translation: required inside it.
     *
     * @param  string  $parameters  The rule's parameters.
     * @param  bool  $required  Whether the field also says `required`.
     * @param  string  $path  The field's key.
     * @param  string  $where  The field, for an error.
     *
     * @throws ContractError When it names anything else, or the field is also `required`.
     */
    private function checkRequiredWith(string $parameters, bool $required, string $path, string $where): void
    {
        $cut = strrpos($path, '.');
        $parent = $cut === false ? null : substr($path, 0, $cut);
        if ($parent === null || str_ends_with($path, '*') || $parameters !== $parent) {
            throw new ContractError(["{$where}: required_with has a translation only as required_with:<its own parent>, which is required inside the parent"]);
        }
        if ($required) {
            throw new ContractError(["{$where}: says both required and required_with:{$parent}"]);
        }
    }

    /**
     * Give a list its items and an object its fields or its values.
     *
     * @param  array<string, mixed>  $schema  The field's schema so far.
     * @param  array<string, mixed>  $children  Its children's nodes.
     * @param  class-string<ApiRequest>  $request  The form request, for an error.
     * @param  string  $path  The field's key.
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @param  bool  $present  Whether the field is surely there whenever its children are checked.
     * @return array{0: array<string, mixed>, 1: bool} The schema, and whether a field of it is required only inside it.
     *
     * @throws ContractError When a list or an object does not say what it holds, or a child is required where it cannot be.
     */
    private function shape(array $schema, array $children, string $request, string $path, SchemaRegistry $registry, bool $present): array
    {
        $where = "{$request} field {$path}";
        $type = $schema['type'] ?? null;
        if ($type !== 'array' && $type !== 'object') {
            if ($children !== []) {
                throw new ContractError(["{$where}: has fields under it but is not an array"]);
            }

            return [$schema, false];
        }
        $each = $children['*'] ?? null;
        /** @var ?array{rules: list<mixed>, children: array<string, mixed>} $each */
        if ($type === 'array') {
            if ($each === null || count($children) !== 1) {
                throw new ContractError(["{$where}: a list declares its items under {$path}.*, and nothing else"]);
            }
            $items = $this->field($each, $request, $path.'.*', $registry);
            if ($items['distinct']) {
                $schema['uniqueItems'] = true;
            }
            $schema['items'] = $items['schema'];

            return [$schema, false];
        }
        if ($each !== null) {
            if (count($children) !== 1) {
                throw new ContractError(["{$where}: an array has named fields or values under *, not both"]);
            }
            $values = $this->field($each, $request, $path.'.*', $registry);
            if ($values['distinct']) {
                throw new ContractError(["{$where}.*: distinct has a translation only on the items of a list"]);
            }

            return [[...$schema, 'additionalProperties' => $values['schema']], false];
        }
        if ($children === []) {
            throw new ContractError(["{$where}: an array declares its fields, or its items with the list rule"]);
        }
        $properties = [];
        $required = [];
        $onlyWithParent = false;
        $problems = [];
        foreach ($children as $name => $child) {
            /** @var array{rules: list<mixed>, children: array<string, mixed>} $child */
            $childPath = $path.'.'.$name;
            $field = $this->field($child, $request, $childPath, $registry, $present);
            if ($field['required'] && ! $present) {
                $problems[] = "{$request} field {$childPath}: the rule required makes {$path} required too, which may be left out or null; give {$path} required, or {$childPath} required_with:{$path}";
            }
            if ($field['distinct']) {
                $problems[] = "{$request} field {$childPath}: distinct has a translation only on the items of a list";
            }
            $properties[$name] = $field['schema'];
            if ($field['required'] || $field['requiredInParent']) {
                $required[] = (string) $name;
            }
            $onlyWithParent = $onlyWithParent || $field['requiredInParent'];
        }
        if ($problems !== []) {
            throw new ContractError($problems);
        }
        $object = ['type' => 'object', 'additionalProperties' => false];
        if ($required !== []) {
            $object['required'] = $required;
        }

        return [[...$object, ...array_diff_key($schema, ['type' => true]), 'properties' => $properties], $onlyWithParent];
    }

    /**
     * A bound, as the type reads it.
     *
     * @param  array<string, mixed>  $schema  The field's schema.
     * @param  string  $name  `min`, `max`, `size` or `between`.
     * @param  string  $parameters  The rule's parameters.
     * @param  string  $where  The field, for an error.
     * @return array<string, mixed>
     *
     * @throws ContractError When the type has no bounds or the parameters are not numbers.
     */
    private function bound(array $schema, string $name, string $parameters, string $where): array
    {
        $keys = match ($schema['type'] ?? null) {
            'string' => ['minLength', 'maxLength'],
            'integer', 'number' => ['minimum', 'maximum'],
            'array' => ['minItems', 'maxItems'],
            'object' => ['minProperties', 'maxProperties'],
            default => throw new ContractError(["{$where}: the rule {$name} has no meaning for its type"]),
        };
        $values = explode(',', $parameters);
        foreach ($values as $value) {
            if (! is_numeric($value)) {
                throw new ContractError(["{$where}: the rule {$name} is not given a number"]);
            }
        }
        $numbers = array_map(static fn (string $value): int|float => str_contains($value, '.') ? (float) $value : (int) $value, $values);
        if ($keys[0] !== 'minimum') {
            $numbers = array_map(static fn (int|float $value): int => (int) $value, $numbers);
        }
        match ($name) {
            'min' => $schema[$keys[0]] = $numbers[0],
            'max' => $schema[$keys[1]] = $numbers[0],
            'size' => [$schema[$keys[0]], $schema[$keys[1]]] = [$numbers[0], $numbers[0]],
            default => [$schema[$keys[0]], $schema[$keys[1]]] = [$numbers[0], $numbers[1] ?? throw new ContractError(["{$where}: between takes two numbers"])],
        };

        return $schema;
    }

    /**
     * The schema of an enum rule: the enum's own schema, or the values it is narrowed to.
     *
     * @param  Enum  $rule  The rule.
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @param  string  $where  The field, for an error.
     * @return array<string, mixed>
     *
     * @throws ContractError When the enum is not a backed enum.
     */
    private function enumRule(Enum $rule, SchemaRegistry $registry, string $where): array
    {
        $read = static fn (string $property): mixed => (new \ReflectionProperty(Enum::class, $property))->getValue($rule);
        $enum = $read('type');
        if (! is_string($enum) || ! is_a($enum, \BackedEnum::class, true)) {
            throw new ContractError(["{$where}: an enum rule names a backed enum"]);
        }
        if ($read('only') !== [] || $read('except') !== []) {
            $values = self::values(substr((string) $rule, strlen('in:')));
            $type = is_int($enum::cases()[0]->value) ? 'integer' : 'string';

            return ['type' => $type, 'enum' => $type === 'integer' ? array_map(static fn (string $value): int => (int) $value, $values) : $values];
        }

        return $this->types->enum($enum, $registry);
    }

    /**
     * The values of an `in` rule, as Laravel writes them: separated by commas, each perhaps in quotes.
     *
     * @param  string  $parameters  The rule's parameters.
     * @return list<string>
     */
    private static function values(string $parameters): array
    {
        return array_map(static fn (?string $value): string => (string) $value, str_getcsv($parameters, ',', '"', ''));
    }

    /**
     * The contract's format of one or more date formats, which must all say the same.
     *
     * @param  string  $parameters  The rule's formats, separated by commas.
     * @param  string  $where  The field, for an error.
     *
     * @throws ContractError For a format with no translation, or formats that disagree.
     */
    private function dateFormat(string $parameters, string $where): string
    {
        $formats = array_unique(array_map(
            static fn (string $format): string => self::DATE_FORMATS[$format] ?? throw new ContractError(["{$where}: the date format {$format} has no translation"]),
            explode(',', $parameters),
        ));
        if (count($formats) !== 1) {
            throw new ContractError(["{$where}: its date formats are a day and a moment both"]);
        }

        return $formats[array_key_first($formats)];
    }

    /**
     * A regular expression as the contract's pattern: delimited by slashes, with no flags.
     *
     * @param  string  $expression  The rule's parameter, such as `/^[a-z]+$/`.
     * @param  string  $where  The field, for an error.
     *
     * @throws ContractError For other delimiters or any flag.
     */
    private function pattern(string $expression, string $where): string
    {
        if (preg_match('#^/(.*)/$#s', $expression, $match) !== 1) {
            throw new ContractError(["{$where}: a regex rule is written /.../ with no flags"]);
        }

        return str_replace('\/', '/', $match[1]);
    }

    /**
     * The field's one type.
     *
     * @param  ?string  $current  The type named so far.
     * @param  string  $type  The type a rule names.
     * @param  string  $where  The field, for an error.
     *
     * @throws ContractError When a second rule names another type.
     */
    private function onlyType(?string $current, string $type, string $where): string
    {
        if ($current === null || $current === $type) {
            return $type;
        }
        // `array` and `list` together are a list.
        if (in_array($current, ['array', 'object'], true) && in_array($type, ['array', 'object'], true)) {
            return 'array';
        }
        throw new ContractError(["{$where}: two rules name its type"]);
    }
}
