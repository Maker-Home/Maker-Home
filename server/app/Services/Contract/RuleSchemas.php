<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Http\Requests\ApiRequest;
use App\Support\Api\FileBodyRequest;
use App\Support\Api\FormBodyRequest;
use App\Support\Contract\ContractError;
use App\Support\Contract\DeclaresSchema;
use App\Support\Contract\Describes;
use App\Support\Contract\Example;
use App\Support\Contract\ExternalTokenInput;
use App\Support\Contract\InputDefault;
use App\Support\Contract\InQuery;
use App\Support\Contract\MinimumFields;
use App\Support\Contract\NamedInput;
use App\Support\Contract\OpaqueBodyRequest;
use App\Support\Contract\PresentedCredentialInput;
use App\Support\Contract\QueryBoolean;
use App\Support\Contract\SchemaRegistry;
use App\Support\Contract\SecretInput;
use Illuminate\Contracts\Container\Container;
use Illuminate\Validation\Rules\Enum;

/**
 * The schemas of an operation's input, from its form request's rules (API-1, SEC-17): the query
 * parameters of a GET or DELETE, or the JSON body of a POST, PUT or PATCH.
 *
 * Each field's rules are translated one by one, and a rule without a translation stops the generator
 * with the field and the rule, so the contract never says less than the validator checks. Presence:
 * `required`, `present` (there, though it may be empty), `sometimes`, `nullable`; `bail` says nothing a
 * caller sees; `required` and `present` are a required field; `required` and `required_with` refuse null,
 * so either beside `nullable` stops the generator, and a list of values that may be null takes null among
 * its values. Laravel reads `required` on a named child as required whatever its parent, so it is taken
 * only where the parent is surely there; under a parent that may be left out or null, a field that must
 * be there whenever its parent is says `required_with:<its parent>`, and the parent says `min:1`, since
 * an empty parent would pass it; `present_with:<its parent>` is the same for a field that must be there
 * and may be null; `required_without:<field>`, a field needed where another is not sent, may be left out
 * as far as a schema can say, so its description says when it is needed. Type: exactly one of `string`,
 * `integer`, `numeric`, `boolean` (in a body; a query's is {@see QueryBoolean}, since the rule refuses
 * the text `true`), `list` (items under `field.*`), `array` (named fields under `field.name`, or values
 * under `field.*`, which make a map), an enum rule (`Rule::enum(MembershipStatus::class)`), or a rule
 * object that {@see DeclaresSchema}, where a free-form object (`x-freeForm`) declares no fields. Bounds:
 * `min`, `max`, `between`, `size`, read as lengths, numbers, items or fields by the type; a body that must
 * carry some of its fields says so with {@see MinimumFields} on the form request. Values: `in` (and
 * `Rule::in`), `email`, `url`, `regex:/.../` without flags, `distinct` on a list's items and nowhere
 * else, `date_format:Y-m-d` (a day) and every ISO 8601 format of a moment at once; each but `distinct` is
 * kept by text alone, so it names the type where no other rule does. Blanks: the API layer refuses a
 * blank string in any field but the caller's own values, and `required` and `required_with` refuse an
 * empty text, list or object, so such a field is written with a least length, number of items or number
 * of fields of one; `sometimes` beside `required` stops it. Words: what a field means, which no rule can
 * say, is {@see Describes} on the form request, for a field of the query or the body, a key inside it, or
 * the body as a whole; a request that checks its input in `after()` keys each check by the field it can
 * fail, and says what it checks of each such field, or stops the generator. {@see InputDefault} is a
 * field's `default`, and {@see Example} the body's `examples`; an object the request names with
 * {@see NamedInput} is written once as a named schema, and referred to wherever an operation takes it. A
 * field the request declares a secret with {@see SecretInput}, or a token an outside system gave with
 * {@see ExternalTokenInput}, is marked `x-secret` on the field's outermost schema, so a client can keep it
 * out of its traces and logs (LOG-3); a secret travels in a JSON body and never in a query, and is said
 * once, of a key the rules declare. The body is JSON, an opaque body ({@see OpaqueBodyRequest}), a file
 * ({@see FileBodyRequest}, sent by a PUT or a POST, which declares no field), or a form
 * ({@see FormBodyRequest}, sent by a POST, each of whose fields is text); a POST may take one field in its
 * query and not its body ({@see InQuery}): a text or a number its rules declare at the top of its input.
 */
final readonly class RuleSchemas
{
    /** The format of a day, the contract's `date`. */
    private const string DAY_FORMAT = 'Y-m-d';

    /**
     * The formats a moment is taken in, which together are the contract's `date-time`: with an offset or
     * `Z`, and with no fraction of a second, milliseconds or microseconds. A field takes all of them or
     * is not a `date-time`.
     */
    private const array MOMENT_FORMATS = ['Y-m-d\TH:i:sP', 'Y-m-d\TH:i:sp', 'Y-m-d\TH:i:s.vP', 'Y-m-d\TH:i:s.vp', 'Y-m-d\TH:i:s.uP', 'Y-m-d\TH:i:s.up'];

    /** The rules that name a field's type, to the contract's type. */
    private const array TYPES = ['string' => 'string', 'integer' => 'integer', 'numeric' => 'number', 'boolean' => 'boolean', 'list' => 'array', 'array' => 'object'];

    /**
     * @param  TypeSchemas  $types  Writes an enum's schema.
     * @param  Container  $container  Laravel's container, which hands a form request's `after()` what it takes, as it does when the request is checked.
     */
    public function __construct(private TypeSchemas $types, private Container $container) {}

    /**
     * An operation's input.
     *
     * @param  ?class-string<ApiRequest>  $request  Its form request; null when it takes none.
     * @param  string  $method  Its HTTP method.
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @return array{query: list<array{name: string, required: bool, description?: string, schema: array<string, mixed>}>, body: ?array{required: bool, properties: array<string, array<string, mixed>>, names: list<string>, minProperties?: int, description?: string, examples?: list<array<string, mixed>>}, opaque: bool, file?: bool, form?: bool}
     *                                                                                                                                                                                                                                                                                                                                                   The query parameters, or the body's fields (with the names of those required), and whether the body is opaque, a file or a form.
     *
     * @throws ContractError When a rule has no translation.
     */
    public function input(?string $request, string $method, SchemaRegistry $registry): array
    {
        if ($request === null) {
            return ['query' => [], 'body' => null, 'opaque' => false];
        }
        $opaque = is_a($request, OpaqueBodyRequest::class, true);
        $file = is_a($request, FileBodyRequest::class, true);
        $form = is_a($request, FormBodyRequest::class, true);
        $typeProblems = $this->typeProblems($request, $method, $file, $form);
        if (method_exists($request, 'validator')) {
            $typeProblems[] = "{$request}: its validator() makes the validation in place of its rules, which the contract is written from";
        }
        if ($typeProblems !== []) {
            throw new ContractError($typeProblems);
        }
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
        $least = $this->leastFields($request, count($fields), $isQuery || $opaque || $file);
        [$words, $bodyWords, $misplaced] = $this->descriptions($request, array_map('strval', array_keys($fields)), array_map('strval', array_keys($rules)), $isQuery || $opaque || $file || $fields === []);
        [$defaults, $misdefaulted] = $this->defaults($request, $fields, $required);
        $unnamed = [];
        foreach ($fields as $field => $schema) {
            $unnamed = [...$unnamed, ...self::unnamedValues($schema, "{$request} field {$field}", $words[$field] ?? null)];
        }
        $problems = [...$problems, ...$misplaced, ...$misdefaulted, ...$unnamed, ...$this->checksBeyondRules($request), ...$this->misplacedSecrets($request, array_map('strval', array_keys($rules)), $isQuery || $opaque || $file),
            ...$this->formProblems($request, $form, $fields), ...$this->inQueryProblems($request, $fields)];
        if ($problems !== []) {
            throw new ContractError($problems);
        }
        foreach ($defaults as $field => $value) {
            $fields[$field]['default'] = $value;
        }
        if (($isQuery || $opaque || $fields === []) && (new \ReflectionClass($request))->getAttributes(Example::class) !== []) {
            throw new ContractError(["{$request}: an example is of a JSON body with fields, and the request takes none"]);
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
        if ($file) {
            return ['query' => [], 'body' => null, 'opaque' => false, 'file' => true];
        }
        $query = [];
        $inQuery = InQuery::fieldOf($request);
        if ($inQuery !== null) {
            $parameter = ['name' => $inQuery, 'required' => in_array($inQuery, $required, true)];
            if (isset($words[$inQuery])) {
                $parameter['description'] = $words[$inQuery];
            }
            $query[] = [...$parameter, 'schema' => $fields[$inQuery]];
            unset($fields[$inQuery], $words[$inQuery]);
            $required = array_values(array_diff($required, [$inQuery]));
        }
        if ($fields === []) {
            return ['query' => $query, 'body' => null, 'opaque' => $opaque, 'form' => $form];
        }
        foreach ($words as $field => $text) {
            $fields[$field]['description'] = self::withWords($text, $fields[$field]);
        }
        $body = ['required' => true, 'properties' => $fields, 'names' => $required];
        if ($least !== null && $least > count($required)) {
            $body['minProperties'] = $least;
        }
        if ($bodyWords !== null) {
            $body['description'] = $bodyWords;
        }
        foreach ((new \ReflectionClass($request))->getAttributes(Example::class) as $example) {
            $body['examples'] = [$example->newInstance()->value];
        }

        return ['query' => $query, 'body' => $body, 'opaque' => false, 'form' => $form];
    }

    /**
     * Where a type of body is sent by a method that does not send it: a file by any but a PUT or a POST, a
     * form by any but a POST, and a field in the query beside a body by any but a POST with fields.
     *
     * @param  class-string<ApiRequest>  $request  The form request.
     * @param  string  $method  Its operation's method.
     * @param  bool  $file  Whether its body is a file.
     * @param  bool  $form  Whether its body is a form.
     * @return list<string>
     */
    private function typeProblems(string $request, string $method, bool $file, bool $form): array
    {
        $problems = [];
        if ($file && ! in_array($method, ['PUT', 'POST'], true)) {
            $problems[] = "{$request}: a file is the body of a PUT or a POST, and its operation is a {$method}";
        }
        if ($form && $method !== 'POST') {
            $problems[] = "{$request}: a form is the body of a POST, and its operation is a {$method}";
        }
        if (InQuery::fieldOf($request) !== null && ($method !== 'POST' || $file)) {
            $problems[] = "{$request}: only a POST with fields takes a field in its query beside its body, and its operation is a {$method}".($file ? ' with a file for its body' : '');
        }

        return $problems;
    }

    /**
     * Where a form's field is not text, which is all a form carries.
     *
     * @param  class-string<ApiRequest>  $request  The form request.
     * @param  bool  $form  Whether its body is a form.
     * @param  array<array-key, array<string, mixed>>  $fields  Its fields' schemas.
     * @return list<string>
     */
    private function formProblems(string $request, bool $form, array $fields): array
    {
        if (! $form) {
            return [];
        }
        $problems = [];
        foreach ($fields as $field => $schema) {
            $type = $schema['type'] ?? null;
            if ($type !== 'string' && $type !== ['string', 'null']) {
                $problems[] = "{$request} field {$field}: a form carries text, and the field is not text";
            }
        }

        return $problems;
    }

    /**
     * Where the field a POST takes in its query is not one its rules declare at the top of its input as a
     * text or a number.
     *
     * @param  class-string<ApiRequest>  $request  The form request.
     * @param  array<array-key, array<string, mixed>>  $fields  Its fields' schemas.
     * @return list<string>
     */
    private function inQueryProblems(string $request, array $fields): array
    {
        $inQuery = InQuery::fieldOf($request);
        if ($inQuery === null) {
            return [];
        }
        if (! array_key_exists($inQuery, $fields)) {
            return ["{$request}: InQuery names {$inQuery}, which its rules do not declare at the top of its input"];
        }
        if (! in_array($fields[$inQuery]['type'] ?? null, ['string', 'integer'], true)) {
            return ["{$request}: InQuery names {$inQuery}, which is not a text or a number, all a query carries"];
        }

        return [];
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
     * @param  list<string>  $keys  Every key its rules declare, for a field inside the input.
     * @param  bool  $noBody  Whether there is no JSON body to describe as a whole: a query, an opaque body or none.
     * @return array{0: array<string, string>, 1: ?string, 2: list<string>} The words by field, the body's own,
     *                                                                      and a problem for each description out of place.
     */
    private function descriptions(string $request, array $fields, array $keys, bool $noBody): array
    {
        $words = [];
        $nested = [];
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
            } elseif (str_contains($described->field, '.')) {
                if (! in_array($described->field, $keys, true)) {
                    $problems[] = "{$request}: a description names {$described->field}, which is not a key its rules declare";
                } elseif (isset($nested[$described->field])) {
                    $problems[] = "{$request}: the field {$described->field} is described twice";
                }
                $nested[$described->field] = true;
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
     * What a form request says its fields are when left out ({@see InputDefault}), each of a field it
     * may be left out of and of the field's type.
     *
     * @param  class-string<ApiRequest>  $request  The form request.
     * @param  array<string, array<string, mixed>>  $fields  The schemas of the fields at the top of its input.
     * @param  list<string>  $required  The fields that must be sent.
     * @return array{0: array<string, string|int|float|bool>, 1: list<string>} The defaults by field, and a problem for each one out of place.
     */
    private function defaults(string $request, array $fields, array $required): array
    {
        $defaults = [];
        $problems = [];
        foreach ((new \ReflectionClass($request))->getAttributes(InputDefault::class) as $attribute) {
            $declared = $attribute->newInstance();
            $type = $fields[$declared->field]['type'] ?? null;
            $types = is_array($type) ? $type : [$type];
            $valueType = match (true) {
                is_bool($declared->value) => 'boolean',
                is_int($declared->value) => 'integer',
                is_float($declared->value) => 'number',
                default => 'string',
            };
            if (! isset($fields[$declared->field])) {
                $problems[] = "{$request}: a default names {$declared->field}, which is not a field its rules declare at the top of the input";
            } elseif (in_array($declared->field, $required, true) || isset($defaults[$declared->field])) {
                $problems[] = "{$request}: a default of {$declared->field} is said once, of a field that may be left out";
            } elseif (! in_array($valueType, $types, true) && ! ($valueType === 'integer' && in_array('number', $types, true))) {
                $problems[] = "{$request}: the default of {$declared->field} is not of the field's type";
            } else {
                $defaults[$declared->field] = $declared->value;
            }
        }

        return [$defaults, $problems];
    }

    /**
     * Where a form request checks its input beyond its rules, in an `after()` hook, which no schema
     * can say: what is wrong with how it says so ({@see Describes::$checkedBeyondRules}). The hook keys
     * each check by the field it can fail, so each such field is said, and only those.
     *
     * @param  class-string<ApiRequest>  $request  The form request.
     * @return list<string>
     */
    private function checksBeyondRules(string $request): array
    {
        $said = [];
        foreach ((new \ReflectionClass($request))->getAttributes(Describes::class) as $attribute) {
            $described = $attribute->newInstance();
            if ($described->checkedBeyondRules) {
                $said[] = $described->field ?? '';
            }
        }
        if (in_array('', $said, true)) {
            return ["{$request}: a check beyond the rules is said of a field, never of the body as a whole"];
        }
        if (! method_exists($request, 'after')) {
            return $said === [] ? [] : ["{$request}: a description says a field is checked beyond the rules, and the request has no after() that checks one"];
        }
        $after = [(new \ReflectionClass($request))->newInstance(), 'after'];
        $checks = is_callable($after) ? $this->container->call($after) : [];
        $checked = [];
        foreach (is_array($checks) ? $checks : [] as $field => $check) {
            if (! is_string($field)) {
                return ["{$request}: its after() returns a check that is not keyed by the field it can fail"];
            }
            $checked[] = $field;
        }
        $problems = [];
        foreach (array_diff($checked, $said) as $field) {
            $problems[] = "{$request}: its after() checks {$field} beyond its rules, and no Describes says of that field, with checkedBeyondRules, what it checks";
        }
        foreach (array_diff($said, $checked) as $field) {
            $problems[] = "{$request}: a description says {$field} is checked beyond the rules, and no check of its after() is keyed by it";
        }

        return $problems;
    }

    /**
     * What is wrong with where a form request declares its secrets ({@see SecretInput}): each is said
     * once, of a key its rules declare, and of a JSON body, since a secret is never put in an address.
     *
     * @param  class-string<ApiRequest>  $request  The form request.
     * @param  list<string>  $keys  Every key its rules declare.
     * @param  bool  $noBody  Whether its input is a query or an opaque body.
     * @return list<string>
     */
    private function misplacedSecrets(string $request, array $keys, bool $noBody): array
    {
        $problems = [];
        $said = [];
        foreach (self::secretsOf($request) as $field) {
            if ($noBody) {
                $problems[] = "{$request}: the secret {$field} travels in a JSON body, and the request takes a query or an opaque body";
            } elseif (! in_array($field, $keys, true)) {
                $problems[] = "{$request}: a secret names {$field}, which is not a key its rules declare";
            } elseif (isset($said[$field])) {
                $problems[] = "{$request}: the secret {$field} is declared twice";
            }
            $said[$field] = true;
        }

        return $problems;
    }

    /**
     * The fields a form request declares secrets ({@see SecretInput}), tokens an outside system gave
     * ({@see ExternalTokenInput}) or credentials a reader scanned ({@see PresentedCredentialInput}), by the
     * key as the rules write it, in the order declared.
     *
     * @param  class-string<ApiRequest>  $request  The form request.
     * @return list<string>
     */
    private static function secretsOf(string $request): array
    {
        $fields = [];
        $class = new \ReflectionClass($request);
        foreach ($class->getAttributes(SecretInput::class) as $attribute) {
            $fields[] = $attribute->newInstance()->field;
        }
        foreach ($class->getAttributes(ExternalTokenInput::class) as $attribute) {
            $fields[] = $attribute->newInstance()->field;
        }
        foreach ($class->getAttributes(PresentedCredentialInput::class) as $attribute) {
            $fields[] = $attribute->newInstance()->field;
        }

        return $fields;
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
     * @param  string  $path  The field's key as the rules write it, such as `place.areaId` or `labels.*`.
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
        $refusesEmpty = false;
        $sometimes = false;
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
                in_array($name, ['required', 'present'], true) => [$required, $refusesEmpty] = [true, $refusesEmpty || $name === 'required'],
                in_array($name, ['required_with', 'present_with'], true) => [$requiredWith, $refusesEmpty] = [$parameters, $refusesEmpty || $name === 'required_with'],
                $name === 'required_without' => $refusesEmpty = true,
                $name === 'nullable' => $nullable = true,
                $name === 'sometimes' => $sometimes = true,
                $name === 'bail' => null,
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
        if ($sometimes && $required) {
            throw new ContractError(["{$where}: says both sometimes and required, so whether it may be left out is not declared"]);
        }
        $refusing = array_values(array_intersect(['required', 'required_with'], array_map(static fn (mixed $rule): string => is_string($rule) ? explode(':', $rule, 2)[0] : '', $node['rules'])));
        if ($nullable && $refusing !== []) {
            throw new ContractError(["{$where}: says {$refusing[0]} beside nullable, and {$refusing[0]} refuses the null that nullable lets in; a field that must be sent and may be null says present"]);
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
        $schema = $this->blankRule($schema, $refusesEmpty, in_array(explode('.', $path)[0], self::ownValuesOf($request), true));
        if ($onlyWithParent && ! $required && ($schema['minProperties'] ?? 0) < 1) {
            throw new ContractError(["{$where}: its fields that say required_with:{$path} are not required in an empty {$path}, which is then accepted; give {$path} min:1"]);
        }
        if (isset($schema['minProperties']) && is_array($schema['required'] ?? null) && $schema['minProperties'] <= count($schema['required'])) {
            // The fields it requires already say it has at least that many.
            unset($schema['minProperties']);
        }
        $words = self::nestedWords($request)[$path] ?? null;
        if ($words !== null) {
            $schema['description'] = self::withWords($words, $schema);
        }
        $name = self::inputNames($request)[$path] ?? null;
        if ($name !== null) {
            $schema = $this->named($name, $schema, $where, $registry);
        }
        if ($nullable) {
            $schema = TypeSchemas::nullable($schema);
        }
        if (in_array($path, self::secretsOf($request), true)) {
            $schema['x-secret'] = true;
        }

        return ['schema' => $schema, 'required' => $required, 'requiredInParent' => $requiredWith !== null, 'distinct' => $distinct, 'plainBoolean' => $plainBoolean];
    }

    /**
     * What the API layer refuses beside the rules, as the schema says it: a blank string in any field but
     * one whose whole value is the caller's own ({@see ApiRequest::ownValues()}), so text is at least one
     * character long; and an empty text, list or object where `required` or `required_with` asks for the
     * field, as Laravel reads those rules.
     *
     * @param  array<string, mixed>  $schema  The field's schema, its bounds written.
     * @param  bool  $refusesEmpty  Whether `required` or `required_with` asks for the field.
     * @param  bool  $ownValue  Whether it is, or is inside, a field whose value is the caller's own.
     * @return array<string, mixed>
     */
    private function blankRule(array $schema, bool $refusesEmpty, bool $ownValue): array
    {
        $type = $schema['type'] ?? null;
        $least = match (true) {
            ($type === 'string' || (is_array($type) && in_array('string', $type, true))) && ! $ownValue && ! isset($schema['enum']) => 'minLength',
            $type === 'array' && $refusesEmpty => 'minItems',
            $type === 'object' && $refusesEmpty => 'minProperties',
            default => null,
        };
        if ($least !== null && (int) ($schema[$least] ?? 0) < 1) {
            $schema[$least] = 1;
        }

        return $schema;
    }

    /**
     * The fields a form request names as the caller's own ({@see ApiRequest::ownValues()}).
     *
     * @param  class-string<ApiRequest>  $request  The form request.
     * @return list<string>
     */
    private static function ownValuesOf(string $request): array
    {
        $method = new \ReflectionMethod($request, 'ownValues');

        /** @var list<string> */
        return $method->invoke((new \ReflectionClass($request))->newInstance());
    }

    /**
     * What a form request says of fields inside its input ({@see Describes} naming a key such as
     * `wording.*.subject`), by the key as the rules write it.
     *
     * @param  class-string<ApiRequest>  $request  The form request.
     * @return array<string, string>
     */
    private static function nestedWords(string $request): array
    {
        $words = [];
        foreach ((new \ReflectionClass($request))->getAttributes(Describes::class) as $attribute) {
            $described = $attribute->newInstance();
            if ($described->field !== null && str_contains($described->field, '.')) {
                $words[$described->field] = $described->text;
            }
        }

        return $words;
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
        if ($children === [] && ($schema['additionalProperties'] ?? null) === true && ($schema['x-freeForm'] ?? false) === true) {
            // A free-form object a rule declares, whose properties belong to what it holds.
            return [$schema, false];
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
            $kept = $type === 'integer' ? array_map(static fn (string $value): int => (int) $value, $values) : $values;

            return ['type' => $type, 'enum' => $kept, 'description' => $this->types->valueWords($enum, $kept)];
        }

        return $this->types->enum($enum, $registry);
    }

    /**
     * A field's words, with what its schema says already, as a narrowed enum's meaning of each value, after them.
     *
     * @param  string  $words  What the form request says the field means.
     * @param  array<string, mixed>  $schema  The field's schema.
     */
    private static function withWords(string $words, array $schema): string
    {
        $own = $schema['description'] ?? null;

        return is_string($own) && $own !== '' ? $words."\n\n".$own : $words;
    }

    /**
     * Each list of allowed values in a field's schema, at any depth, that leaves a value with no stated meaning
     * (API-1): every value is named in backquotes in its schema's words or the field's, or the words say the values
     * are the keys of a catalogue. A named schema is its own and is written with its meanings.
     *
     * @param  array<string, mixed>  $schema  The field's schema.
     * @param  string  $where  The field, for a problem.
     * @param  ?string  $outer  The words of the field the schema stands in, as a list's.
     * @return list<string>
     */
    private static function unnamedValues(array $schema, string $where, ?string $outer): array
    {
        $own = is_string($schema['description'] ?? null) ? $schema['description'] : null;
        $words = ($own ?? '')."\n".($outer ?? '');
        $problems = [];
        if (is_array($schema['enum'] ?? null) && ! str_contains($words, 'x-catalogues.')) {
            $values = array_values(array_filter($schema['enum'], static fn (mixed $value): bool => $value !== null));
            $unnamed = array_values(array_filter($values, static fn (mixed $value): bool => count($values) > 1 && ! str_contains($words, '`'.(is_scalar($value) ? (string) $value : '').'`')));
            if ($unnamed !== []) {
                $problems[] = "{$where}: its words give no meaning for ".implode(', ', array_map(static fn (mixed $value): string => is_scalar($value) ? (string) $value : '', $unnamed)).'; name each value in backquotes, or take an enum rule';
            }
        }
        foreach (is_array($schema['properties'] ?? null) ? $schema['properties'] : [] as $name => $property) {
            if (is_array($property)) {
                /** @var array<string, mixed> $property */
                $problems = [...$problems, ...self::unnamedValues($property, "{$where}.{$name}", null)];
            }
        }
        if (is_array($schema['items'] ?? null)) {
            /** @var array<string, mixed> $items */
            $items = $schema['items'];
            $problems = [...$problems, ...self::unnamedValues($items, "{$where}.*", $own ?? $outer)];
        }

        return $problems;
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
     * The contract's format of a `date_format` rule's formats: a day alone, or every format of a moment.
     *
     * @param  string  $parameters  The rule's formats, separated by commas.
     * @param  string  $where  The field, for an error.
     *
     * @throws ContractError For formats that are neither.
     */
    private function dateFormat(string $parameters, string $where): string
    {
        $formats = explode(',', $parameters);
        if ($formats === [self::DAY_FORMAT]) {
            return 'date';
        }
        $moments = self::MOMENT_FORMATS;
        sort($formats);
        sort($moments);
        if ($formats !== $moments) {
            throw new ContractError(["{$where}: a date_format is a day (".self::DAY_FORMAT.') or a moment in every one of the formats '.implode(',', self::MOMENT_FORMATS).', which the contract writes as date-time']);
        }

        return 'date-time';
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

        // `\A` and `\z`, which PHP reads as the text's very start and end, are `^` and `$` in the contract's dialect.
        return (string) preg_replace(['#^\\\\A#', '#\\\\z$#'], ['^', '$'], str_replace('\/', '/', $match[1]));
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
