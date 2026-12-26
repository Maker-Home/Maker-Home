<?php

declare(strict_types=1);

namespace App\Services\Contract;

use App\Contracts\Includes\RecordIncludeName;
use App\Contracts\PersonRecordResource;
use App\Contracts\TextResource;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\VisibilityClass;
use App\Enums\Contract\StringFormat;
use App\Http\Resources\Reference;
use App\Services\Includes\RecordIncludes;
use App\Support\Api\OpaqueResponse;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\Page;
use App\Support\Api\RecordTag;
use App\Support\Api\RefusalResponse;
use App\Support\Api\ResponseWriter;
use App\Support\Api\ServedDocument;
use App\Support\Api\Visibility;
use App\Support\Api\VisibleOutsideClass;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\AtMost;
use App\Support\Contract\ContractError;
use App\Support\Contract\ContractFrame;
use App\Support\Contract\DocType;
use App\Support\Contract\Example;
use App\Support\Contract\FieldPresence;
use App\Support\Contract\Format;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\MayBeLeftOut;
use App\Support\Contract\ReadAlone;
use App\Support\Contract\References;
use App\Support\Contract\SchemaRegistry;
use App\Support\Contract\ShownWith;
use App\Support\Files\StoredFileDownload;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

/**
 * The schemas of answers, from the PHP types that declare them (API-1, SEC-10).
 *
 * An answer is a resource class: `final readonly`, its public properties its fields in their order, as
 * {@see ResponseWriter} writes them. A property's type is its schema: `string`, `int`,
 * `float` and `bool` as they are, a {@see PublicId} as an id, a `DateTimeInterface` as a UTC date and time,
 * a backed enum as its values, another resource class as an object, and `array` as the list or the map
 * its doc comment declares (`@param list<Plan> $plans`, `array<string, PublicId> $ids`, and
 * `array<string, mixed>` for an object whose values the contract leaves open). A union of plain types
 * (`string|float|bool|null`), as a property's type or a doc comment's, is a value of any of them. A `\stdClass` is a JSON object kept as one, of any properties. A nullable type may also be null, or, where the
 * property says {@see MayBeLeftOut}, is left out when null. A text field says what it holds with
 * {@see Format}; a field of a person carries its {@see Visibility}, and its {@see VisibleOutsideClass} where it has one, and {@see AlwaysPresent} where every
 * caller of every operation that answers it sees it. A field that a row of a list leaves out says
 * {@see ReadAlone}, and the contract marks it `x-readAlone`. A field that only a caller who holds a
 * permission is given says {@see ShownWith}, is never required, and the contract names the permission as
 * `x-shownWith`, always a list, any one of which shows it. A field that only a read that sent `include`
 * carries says {@see IncludeDependent}, is never required, and a map of what was given is the record's
 * schema of its includes, `<name>Included`. Each class is one named schema, named for the
 * class, described by its doc comment's first sentence and shown by its {@see Example}; an enum is
 * described by its header's first paragraph and a line for each value, its case's doc comment, but for a
 * catalogue whose values `x-catalogues` explains ({@see CatalogueBlock::explainsValues()}); a {@see Page} of a class is the schema
 * `<name>List`. The published contract, served whole, is a {@see ServedDocument}; a stored file, sent as
 * an attachment, is a {@see StoredFileDownload}, a binary answer; a text document ({@see TextResource}) is
 * text of the media type its class names; and no other response an operation
 * makes itself is an answer. Nothing is guessed: a property with no type, an array with no declared items,
 * or a type an answer cannot carry stops the generator with the class and the property.
 */
final readonly class TypeSchemas
{
    /**
     * @param  DeclaredTypes  $types  Reads doc comment types.
     * @param  CatalogueBlock  $catalogues  How an enum's field is written.
     * @param  RecordIncludes  $includes  Every read's includes, for a record's schema of them.
     * @param  Router  $router  The application's routes, where a list include's operation is found.
     * @param  OperationDeclarations  $declarations  Says which route is which operation.
     * @param  RecordTag  $tags  Says which record carries a version tag, and where.
     */
    public function __construct(
        private DeclaredTypes $types,
        private CatalogueBlock $catalogues,
        private RecordIncludes $includes,
        private Router $router,
        private OperationDeclarations $declarations,
        private RecordTag $tags,
    ) {}

    /**
     * What an operation answers when it succeeds: the schema of its body, or null for none.
     *
     * @param  \ReflectionMethod  $invoke  The controller's `__invoke`.
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @return array{schema: ?array<string, mixed>, opaque?: bool, withheld?: bool, tagged?: bool, page?: bool, file?: bool, text?: string} The body's schema; null
     *                                                                                                                                      when it answers with no body;
     *                                                                                                                                      `opaque` when it answers with no
     *                                                                                                                                      body or a body of a plugin's;
     *                                                                                                                                      `withheld` when the record it
     *                                                                                                                                      answers may not be given, which
     *                                                                                                                                      is answered as not found;
     *                                                                                                                                      `tagged` when the record it
     *                                                                                                                                      answers carries a version tag;
     *                                                                                                                                      `page` when it is a page of a list;
     *                                                                                                                                      `file` when it is a stored file;
     *                                                                                                                                      `text`, the media type of a text
     *                                                                                                                                      document it answers.
     *
     * @throws ContractError When the return type is not one an operation may declare.
     */
    public function getResponseSchema(\ReflectionMethod $invoke, SchemaRegistry $registry): array
    {
        $where = 'the return type of '.$invoke->getDeclaringClass()->getName().'::__invoke';
        $returned = $invoke->getReturnType();
        $names = [];
        if ($returned instanceof \ReflectionNamedType) {
            if ($returned->allowsNull() && in_array($returned->getName(), [Refusal::class, RefusalResponse::class], true)) {
                // null|Refusal or null|RefusalResponse: no body, or a refusal.
                return ['schema' => null];
            }
            if ($returned->allowsNull() && $returned->getName() !== 'null') {
                throw new ContractError(["{$where} is nullable, so it would answer with a body or with none"]);
            }
            $names = [$returned->getName()];
        } elseif ($returned instanceof \ReflectionUnionType) {
            foreach ($returned->getTypes() as $type) {
                $names[] = $type instanceof \ReflectionNamedType ? $type->getName() : '';
            }
        } else {
            throw new ContractError(["{$where} is not declared"]);
        }
        // A refusal, or a refusal answered with headers of its own (`Retry-After`), is not the answer's body.
        $names = array_values(array_filter($names, static fn (string $name): bool => $name !== Refusal::class && $name !== RefusalResponse::class));
        if (in_array(OpaqueResponse::class, $names, true)) {
            // A plugin's own answer, empty where it gave none.
            if ($names !== [OpaqueResponse::class]) {
                throw new ContractError(["{$where} answers a plugin's body, and so answers it, empty or not, and nothing else"]);
            }

            return ['schema' => null, 'opaque' => true];
        }
        if (count($names) !== 1) {
            throw new ContractError(["{$where} names more than one answer besides a refusal"]);
        }
        $name = $names[0];
        if ($name === 'null') {
            return ['schema' => null];
        }
        if ($name === StoredFileDownload::class) {
            // A stored file, its bytes as an attachment: a binary answer with no schema of fields.
            return ['schema' => null, 'file' => true];
        }
        if (is_a($name, TextResource::class, true)) {
            // A text document of one media type, which its class names: text, never empty.
            return ['schema' => null, 'text' => $name::mediaType()];
        }
        if ($name === Page::class) {
            return ['schema' => $this->pageOf($invoke, $registry, $where), 'page' => true];
        }
        if ($name === ServedDocument::class) {
            // A document the operation serves whole, the published contract: an object of any fields.
            return ['schema' => ['type' => 'object', 'additionalProperties' => true]];
        }
        if (is_a($name, Response::class, true)) {
            throw new ContractError(["{$where} is {$name}, a response the operation makes itself, which declares nothing of its body; an answer is a resource class"]);
        }
        if (! class_exists($name)) {
            throw new ContractError(["{$where} is {$name}, which an operation cannot answer"]);
        }

        return ['schema' => $this->resource($name, $registry), 'withheld' => $this->classMayBeWithheld($name, []), 'tagged' => $this->tags->carries($name)];
    }

    /**
     * A reference to the named schema of a resource class, written the first time.
     *
     * @param  class-string  $class  The resource class.
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @return array<string, mixed>
     *
     * @throws ContractError When the class is not a resource class, or a property declares too little.
     */
    public function resource(string $class, SchemaRegistry $registry): array
    {
        $reflection = new \ReflectionClass($class);
        if (! $reflection->isFinal() || ! $reflection->isReadOnly() || $reflection->isEnum() || $reflection->isAbstract()) {
            throw new ContractError(["{$class} is not a final readonly resource class"]);
        }

        return $registry->reference(lcfirst($reflection->getShortName()), $class, fn (): array => $this->resourceSchema($reflection, $registry));
    }

    /**
     * A reference to the named schema of an enum's values.
     *
     * @param  class-string<\BackedEnum>  $enum  The enum.
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @return array<string, mixed>
     */
    public function enum(string $enum, SchemaRegistry $registry): array
    {
        return $registry->reference($this->catalogues->schemaName($enum), $enum, function () use ($enum): array {
            $schema = $this->catalogues->schemaOf($enum);
            if (isset($schema['description'])) {
                return $schema;
            }
            $reflection = new \ReflectionEnum($enum);
            $header = $this->types->firstParagraph($reflection);
            if ($header === null) {
                throw new ContractError(["{$enum} has no doc comment, which says what its values are"]);
            }
            if ($this->catalogues->explainsValues($enum)) {
                // These values mean what their rows in `x-catalogues` say.
                $schema['description'] = $header;

                return $schema;
            }
            $lines = [];
            $missing = [];
            foreach ($reflection->getCases() as $case) {
                /** @var \ReflectionEnumBackedCase $case */
                $meaning = $this->types->meaning($case);
                if ($meaning === null) {
                    $missing[] = "{$enum}::{$case->getName()} has no doc comment, which says what its value means";

                    continue;
                }
                $lines[] = '- `'.$case->getBackingValue().'`: '.$meaning;
            }
            if ($missing !== []) {
                throw new ContractError($missing);
            }
            $schema['description'] = $header."\n\n".implode("\n", $lines);

            return $schema;
        });
    }

    /**
     * What each of some values of an enum means, as the schema of an enum rule narrowed to them says it: that each
     * is a key of the catalogue the enum's values are, or a line for each from its case's doc comment.
     *
     * @param  class-string<\BackedEnum>  $enum  The enum.
     * @param  list<int|string>  $values  The values kept, each one of the enum's.
     *
     * @throws ContractError Naming each kept case with no doc comment.
     */
    public function valueWords(string $enum, array $values): string
    {
        $catalogue = $this->catalogues->catalogueOf($enum);
        if ($catalogue !== null) {
            return "A key from x-catalogues.{$catalogue}.";
        }
        $lines = [];
        $missing = [];
        foreach ((new \ReflectionEnum($enum))->getCases() as $case) {
            /** @var \ReflectionEnumBackedCase $case */
            if (! in_array($case->getBackingValue(), $values, true)) {
                continue;
            }
            $meaning = $this->types->meaning($case);
            if ($meaning === null) {
                $missing[] = "{$enum}::{$case->getName()} has no doc comment, which says what its value means";

                continue;
            }
            $lines[] = '- `'.$case->getBackingValue().'`: '.$meaning;
        }
        if ($missing !== []) {
            throw new ContractError($missing);
        }

        return implode("\n", $lines);
    }

    /**
     * A reference to the schema of what a record's read gives for its includes, written the first time:
     * an object of each include added for the read, by name, none required; a list include is its list's
     * own answer, as the operation that goes on from it declares it, and an object include its resource.
     *
     * @param  \ReflectionClass<covariant object>  $record  The record's resource class.
     * @param  class-string<RecordIncludeName>  $names  The enum of its includes.
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @return array<string, mixed>
     *
     * @throws ContractError When a list include's operation is not among the routes, or an include cannot be written.
     */
    private function includedSchema(\ReflectionClass $record, string $names, SchemaRegistry $registry): array
    {
        $read = $names::read();

        return $registry->reference(self::includedSchemaName($record), 'the includes of '.$read, function () use ($read, $registry): array {
            $properties = [];
            $problems = [];
            foreach ($this->includes->of($read) as $include) {
                $name = (string) $include->name()->value;
                $continuedBy = $include->getListOperationId();
                if ($continuedBy === null) {
                    $resource = (string) $include->resource();
                    if (! class_exists($resource)) {
                        $problems[] = "the include {$name} of {$read} answers {$resource}, which is not a class";

                        continue;
                    }
                    $properties[$name] = $this->resource($resource, $registry);

                    continue;
                }
                $controller = $this->controllerOf($continuedBy);
                $answer = $controller === null ? null : $this->getResponseSchema(new \ReflectionMethod($controller, '__invoke'), $registry)['schema'];
                if ($answer === null) {
                    $problems[] = "the include {$name} of {$read} is continued by {$continuedBy}, which is no operation that answers a body";

                    continue;
                }
                $properties[$name] = $answer;
            }
            if ($problems !== []) {
                throw new ContractError($problems);
            }

            return [
                'type' => 'object',
                'additionalProperties' => false,
                'description' => 'What the read gave for the includes named, each under its name: given only by a read that sent include.',
                'properties' => $properties === [] ? new \stdClass : $properties,
            ];
        });
    }

    /**
     * The controller of an operation, by its id, among the application's routes.
     *
     * @param  string  $operationId  The operation's id.
     * @return ?class-string Null where no operation has that id.
     */
    private function controllerOf(string $operationId): ?string
    {
        foreach ($this->router->getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            if ($this->declarations->isOperation($route) && $this->declarations->operationId($route) === $operationId) {
                $controller = $route->getControllerClass();

                return is_string($controller) && class_exists($controller) && method_exists($controller, '__invoke') ? $controller : null;
            }
        }

        return null;
    }

    /**
     * The name of the schema of what a record's read gives for its includes: the record's schema name
     * with `Included` after it, as `personIncluded`.
     *
     * @param  \ReflectionClass<covariant object>  $record  The record's resource class.
     */
    public static function includedSchemaName(\ReflectionClass $record): string
    {
        return lcfirst($record->getShortName()).'Included';
    }

    /**
     * A schema that may also be null.
     *
     * @param  array<string, mixed>  $schema  The schema.
     * @return array<string, mixed>
     */
    public static function nullable(array $schema): array
    {
        if (isset($schema['$ref'])) {
            return ['oneOf' => [$schema, ['type' => 'null']]];
        }
        $type = $schema['type'] ?? null;
        $schema['type'] = is_array($type) ? [...$type, 'null'] : [$type, 'null'];
        // A value that may be null is null or one of the values, so null is among them.
        if (is_array($schema['enum'] ?? null) && ! in_array(null, $schema['enum'], true)) {
            $schema['enum'][] = null;
        }

        return $schema;
    }

    /**
     * The schema of a page of a list, named `<item>List`.
     *
     * @param  \ReflectionMethod  $invoke  The controller's `__invoke`, whose doc comment names the item.
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @param  string  $where  The return type, for an error.
     * @return array<string, mixed>
     *
     * @throws ContractError When the doc comment does not say what the page holds.
     */
    private function pageOf(\ReflectionMethod $invoke, SchemaRegistry $registry, string $where): array
    {
        $doc = $this->types->returned($invoke);
        $item = null;
        if ($doc !== null) {
            foreach ($this->parse($doc, $invoke->getDeclaringClass(), $where) as $alternative) {
                if ($alternative->name === Page::class && count($alternative->arguments) === 1 && count($alternative->arguments[0]) === 1) {
                    $item = $alternative->arguments[0][0];
                }
            }
        }
        if ($item === null || $item->isKeyword() || ! class_exists($item->name)) {
            throw new ContractError(["{$where} is a Page, and no @return line says Page<ResourceClass>"]);
        }
        $itemReference = $this->resource($item->name, $registry);
        $itemName = substr((string) $itemReference['$ref'], strlen('#/components/schemas/'));

        return $registry->reference($itemName.'List', Page::class.'<'.$item->name.'>', static fn (): array => [
            'type' => 'object',
            'additionalProperties' => false,
            'required' => ['items', 'nextCursor', 'previousCursor'],
            'properties' => [
                'items' => ['type' => 'array', 'items' => $itemReference],
                'nextCursor' => ['type' => ['string', 'null'], 'description' => 'The cursor for the next page. Null on the last page.'],
                'previousCursor' => ['type' => ['string', 'null'], 'description' => 'The cursor for the page before. Null on the first page.'],
                'totalSize' => ['type' => 'integer', 'minimum' => 0, 'description' => 'How many records the list holds for this caller under the filters sent, at most 10,000. Given only where returnTotalSize is sent, and left out where the count was stopped for its time.'],
                'totalSizeIsMore' => ['type' => 'boolean', 'description' => 'Whether the count stopped at 10,000 and the list holds more. Given with totalSize.'],
            ],
        ]);
    }

    /**
     * The schema of a resource class's fields.
     *
     * A field is required where it is always there, by the one rule the answer writer keeps
     * ({@see FieldPresence::alwaysThere()}): a field of a resource that is not a person's but for one
     * that says {@see MayBeLeftOut}, and a field of a person's record only where it says
     * {@see AlwaysPresent}. A record whose required field cannot be written is not given, so a field
     * that holds it is never written without it.
     *
     * @param  \ReflectionClass<covariant object>  $class  The class.
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @return array<string, mixed>
     *
     * @throws ContractError When a property declares too little.
     */
    private function resourceSchema(\ReflectionClass $class, SchemaRegistry $registry): array
    {
        $isPerson = $class->implementsInterface(PersonRecordResource::class);
        $properties = [];
        $required = [];
        $problems = [];
        $constructor = $class->getConstructor();
        foreach ($class->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $where = $class->getName().'::$'.$property->getName();
            $visibility = $property->getAttributes(Visibility::class);
            $alwaysPresent = $property->getAttributes(AlwaysPresent::class) !== [];
            $mayBeLeftOut = $property->getAttributes(MayBeLeftOut::class) !== [];
            $readAlone = $property->getAttributes(ReadAlone::class) !== [];
            $shownWith = $property->getAttributes(ShownWith::class);
            if ($shownWith !== [] && $alwaysPresent) {
                $problems[] = "{$where}: a field shown with a permission is left out for a caller who lacks it, so it is never always there";

                continue;
            }
            if ($readAlone && $alwaysPresent) {
                $problems[] = "{$where}: a field read alone is left out of a row of a list, so it is never always there";

                continue;
            }
            if ($visibility !== [] && ! $isPerson) {
                $problems[] = "{$where}: only a field of a person's record carries a visibility class";

                continue;
            }
            if ($alwaysPresent && ! $isPerson) {
                $problems[] = "{$where}: AlwaysPresent is said of a field of a person's record; every other field is there unless it may be left out";

                continue;
            }
            if ($mayBeLeftOut && ($isPerson || ! (bool) $property->getType()?->allowsNull())) {
                $problems[] = "{$where}: MayBeLeftOut is said of a nullable field of a record that is not a person's, which is left out when it is null";

                continue;
            }
            try {
                $schema = $this->propertySchema($property, $constructor, $registry, $where, $mayBeLeftOut);
            } catch (ContractError $error) {
                $problems = [...$problems, ...$error->problems];

                continue;
            }
            if ($visibility !== []) {
                $schema['x-visibility'] = $visibility[0]->newInstance()->class->value;
            }
            $beyond = $property->getAttributes(VisibleOutsideClass::class);
            if ($beyond !== []) {
                $schema['x-visibleOutsideClass'] = $beyond[0]->newInstance()->words;
            }
            $references = $property->getAttributes(References::class);
            if ($references !== []) {
                $schema['x-references'] = $references[0]->newInstance()->type;
                if ($schema['x-references'] === References::PERSON) {
                    $schema = $this->ofPersonReference($schema, $registry);
                }
            }
            if ($readAlone) {
                $schema['x-readAlone'] = true;
            }
            if ($shownWith !== []) {
                $schema['x-shownWith'] = array_map(static fn (Permission $permission): string => $permission->value, $shownWith[0]->newInstance()->permissions);
            }
            if (FieldPresence::alwaysThere($property, $isPerson)) {
                $required[] = $property->getName();
            }
            $properties[$property->getName()] = $schema;
        }
        if ($problems !== []) {
            throw new ContractError($problems);
        }
        [$properties, $required] = $this->withTag($class->getName(), $properties, $required);
        $schema = ['type' => 'object', 'additionalProperties' => false];
        if ($isPerson) {
            $schema['x-personRecord'] = true;
        }
        if ($required !== []) {
            $schema['required'] = $required;
        }
        $description = $this->types->firstSentence($class);
        if ($description !== null) {
            $schema['description'] = $description;
        }
        foreach ($class->getAttributes(Example::class) as $example) {
            $schema['examples'] = [$this->exampleWithTags($class, $example->newInstance()->value)];
        }
        $schema['properties'] = $properties === [] ? new \stdClass : $properties;

        return $schema;
    }

    /**
     * A field's schema with each `reference` it holds written as `personReference`, a mention of a person
     * with the address of their picture ({@see ResponseWriter::PHOTO_URL}).
     *
     * @param  array<array-key, mixed>  $schema  The field's schema.
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @return array<array-key, mixed>
     */
    private function ofPersonReference(array $schema, SchemaRegistry $registry): array
    {
        $plain = SchemaRegistry::refTo(lcfirst((new \ReflectionClass(Reference::class))->getShortName()))['$ref'];
        foreach ($schema as $key => $value) {
            if ($key === '$ref' && $value === $plain) {
                $schema[$key] = $this->personReference($registry)['$ref'];
            } elseif (is_array($value)) {
                $schema[$key] = $this->ofPersonReference($value, $registry);
            }
        }

        return $schema;
    }

    /**
     * A reference to the schema of a mention of a person, `personReference`, written the first time: the
     * reference's fields and the address of the person's picture. The contract frame's refusal of a
     * check-in refers to it, so the generator writes it whatever the operations mention.
     *
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @return array{'$ref': string}
     */
    public function personReference(SchemaRegistry $registry): array
    {
        return $registry->reference('personReference', 'a mention of a person', function () use ($registry): array {
            $this->resource(Reference::class, $registry);
            $schema = $this->resourceSchema(new \ReflectionClass(Reference::class), $registry);
            $schema['description'] = 'A person mentioned inside another record\'s answer: their id, their name and the address of their picture.';
            $example = $schema['examples'][0] ?? [];
            $schema['examples'] = [[...$example, ResponseWriter::PHOTO_URL => 'https://server.example.org/api/v1/people/Kq7m8sHd/photo?v=3f9a1c2b7d4e5f60']];
            $properties = $schema['properties'];
            $properties[ResponseWriter::PHOTO_URL] = [
                'type' => ['string', 'null'],
                'format' => StringFormat::Uri->value,
                'description' => 'The address of the picture the person is shown by, the photo they gave or their Gravatar: readPersonPhoto for the person on this server, whose query changes when the picture does, so a changed picture is a new address. Null where they have none. Given to a caller who sees the person\'s profile, and to an instructor whose student the person is, the callers readPersonPhoto gives the picture to; left out for any other caller, who is still given the name.',
                'x-visibility' => VisibilityClass::Profile->value,
            ];
            $schema['properties'] = $properties;

            return $schema;
        });
    }

    /**
     * A record's fields and required fields with its version tag, `etag`, where the answer writer writes
     * it ({@see RecordTag}): required, right after `id` or the key, or first; unchanged for a class that
     * carries none.
     *
     * @param  class-string  $class  The resource class.
     * @param  array<string, array<string, mixed>>  $properties  Its fields' schemas, in order.
     * @param  list<string>  $required  Its required fields, in order.
     * @return array{0: array<string, array<string, mixed>>, 1: list<string>}
     */
    private function withTag(string $class, array $properties, array $required): array
    {
        $after = $this->tags->place($class);
        if ($after === null) {
            return [$properties, $required];
        }
        $tag = ['type' => 'string', 'description' => RecordTag::DESCRIPTION];
        $placedProperties = $after === '' || ! isset($properties[$after]) ? [RecordTag::FIELD => $tag] : [];
        foreach ($properties as $name => $schema) {
            $placedProperties[$name] = $schema;
            if ($name === $after) {
                $placedProperties[RecordTag::FIELD] = $tag;
            }
        }
        $placedRequired = $after === '' || ! in_array($after, $required, true) ? [RecordTag::FIELD] : [];
        foreach ($required as $name) {
            $placedRequired[] = $name;
            if ($name === $after) {
                $placedRequired[] = RecordTag::FIELD;
            }
        }

        return [$placedProperties, $placedRequired];
    }

    /**
     * A record's example with the version tag of each record in it, where the answer writer writes it: the
     * tag an answer of exactly those fields would carry ({@see RecordTag}), so an example is a body its
     * schema takes, and a resource's example declares its fields alone.
     *
     * @param  \ReflectionClass<covariant object>  $class  The resource class.
     * @param  array<array-key, mixed>  $example  Its example, or a nested record's.
     * @return array<array-key, mixed>
     */
    private function exampleWithTags(\ReflectionClass $class, array $example): array
    {
        foreach ($class->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $name = $property->getName();
            if ($property->isStatic() || ! is_array($example[$name] ?? null)) {
                continue;
            }
            $type = $property->getType();
            if ($type instanceof \ReflectionNamedType && ! $type->isBuiltin() && class_exists($type->getName()) && ! is_a($type->getName(), \UnitEnum::class, true)) {
                $example[$name] = $this->exampleWithTags(new \ReflectionClass($type->getName()), $example[$name]);

                continue;
            }
            $doc = $this->types->property($property);
            $constructor = $class->getConstructor();
            if ($doc === null && $constructor !== null && $property->isPromoted()) {
                $doc = $this->types->parameter($constructor, $name);
            }
            $item = null;
            foreach ($doc === null ? [] : $this->parse($doc['type'], $property->getDeclaringClass(), $class->getName().'::$'.$name) as $alternative) {
                $last = $alternative->arguments === [] ? [] : $alternative->arguments[array_key_last($alternative->arguments)];
                foreach (in_array($alternative->name, ['list', 'array'], true) ? $last : [] as $one) {
                    $item = ! $one->isKeyword() && class_exists($one->name) && ! is_a($one->name, \UnitEnum::class, true) && ! is_a($one->name, \DateTimeInterface::class, true) && $one->name !== PublicId::class ? $one->name : $item;
                }
            }
            if ($item !== null) {
                $nested = new \ReflectionClass($item);
                $example[$name] = array_map(fn (mixed $one): mixed => is_array($one) ? $this->exampleWithTags($nested, $one) : $one, $example[$name]);
            }
        }
        if (! $this->tags->carries($class->getName())) {
            return $example;
        }

        /** @var array<string, mixed> $example */
        return $this->tags->placed($class->getName(), $example, $this->tags->tag($example, false));
    }

    /**
     * Whether a field of this type may hold a record that is not given to the caller, as the answer
     * writer judges it by {@see FieldPresence::withholdsItsRecord()}: a person's record that has a field
     * said to be {@see AlwaysPresent}, which is not given where the caller may not see that field, or
     * any other record with a field that withholds it and is of such a type.
     *
     * @param  ?\ReflectionType  $type  The field's type.
     * @param  list<string>  $seen  The classes already being asked about, so a record that holds itself ends.
     */
    private function mayBeWithheld(?\ReflectionType $type, array $seen): bool
    {
        return $type instanceof \ReflectionNamedType && ! $type->isBuiltin() && $this->classMayBeWithheld($type->getName(), $seen);
    }

    /**
     * Whether a record of a class may not be given to the caller ({@see self::mayBeWithheld()}).
     *
     * @param  list<string>  $seen  The classes already being asked about.
     */
    private function classMayBeWithheld(string $class, array $seen): bool
    {
        if (in_array($class, $seen, true) || ! class_exists($class) || is_a($class, \UnitEnum::class, true)
            || is_a($class, \DateTimeInterface::class, true) || $class === PublicId::class) {
            return false;
        }
        $reflection = new \ReflectionClass($class);
        $isPerson = $reflection->implementsInterface(PersonRecordResource::class);
        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic() || ! FieldPresence::withholdsItsRecord($property, $isPerson)) {
                continue;
            }
            if ($isPerson || $this->mayBeWithheld($property->getType(), [...$seen, $class])) {
                return true;
            }
        }

        return false;
    }

    /**
     * The schema of one field.
     *
     * @param  ?\ReflectionMethod  $constructor  The class's constructor, whose doc comment may describe it.
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @param  string  $where  The property, for an error.
     * @param  bool  $mayBeLeftOut  Whether null is written by leaving the field out, so is not a value.
     * @return array<string, mixed>
     *
     * @throws ContractError When the property declares too little.
     */
    private function propertySchema(\ReflectionProperty $property, ?\ReflectionMethod $constructor, SchemaRegistry $registry, string $where, bool $mayBeLeftOut): array
    {
        $type = $property->getType();
        $doc = $this->types->property($property);
        if ($doc === null && $constructor !== null && $property->isPromoted()) {
            $doc = $this->types->parameter($constructor, $property->getName());
        }
        $scalars = $type instanceof \ReflectionUnionType ? $this->scalarUnion($type) : null;
        if ($type instanceof \ReflectionUnionType && self::isJsonValue($type)) {
            // Any JSON value, whose shape the contract leaves to what the field holds.
            [$name, $nullable] = ['json', false];
            $schema = ['x-freeForm' => true];
        } elseif ($scalars !== null) {
            [$name, $nullable] = ['scalars', $scalars['nullable']];
            $schema = ['type' => count($scalars['types']) === 1 ? $scalars['types'][0] : $scalars['types']];
        } else {
            [$name, $nullable] = $this->nativeType($type, $where);
            $context = $property->getDeclaringClass();
            if ($name === 'array' && $doc !== null && $property->getAttributes(IncludeDependent::class) !== [] && preg_replace('/\s+/', '', $doc['type']) === 'array<string,object>') {
                // What a read gave for the includes named: the record's own schema of its includes, which
                // the generator writes from the includes added for its read.
                $schema = $this->includedSchema($context, $property->getAttributes(IncludeDependent::class)[0]->newInstance()->names, $registry);
            } elseif ($name === 'array') {
                $union = $doc === null ? [] : $this->parse($doc['type'], $context, $where);
                $schema = $this->docSchema(array_values(array_filter($union, static fn (DocType $alternative): bool => $alternative->name !== 'null')), $context, $registry, $where);
            } else {
                $schema = $this->namedSchema($name, $registry, $where);
            }
        }
        $format = $property->getAttributes(Format::class);
        if ($format !== []) {
            $value = $format[0]->newInstance()->format->value;
            if ($name === 'string') {
                $schema['format'] = $value;
            } elseif ($name === 'array' && ($schema['type'] ?? null) === 'array' && is_array($schema['items'] ?? null) && ($schema['items']['type'] ?? null) === 'string') {
                $schema['items']['format'] = $value;
            } else {
                throw new ContractError(["{$where}: a format is declared on text alone, or on a list of text, where it is each item's"]);
            }
        }
        $cap = self::capOf($property, $schema, $where);
        if ($cap !== null) {
            $schema['maxItems'] = $cap;
        }
        if ($property->getAttributes(ReadAlone::class) !== [] || $property->getAttributes(IncludeDependent::class) !== []) {
            // A field read alone is null in PHP in a row, which leaves it out: its `@var` says what an answer holds.
            if ($this->types->property($property) === null) {
                throw new ContractError(["{$where}: a field read alone says with @var what an answer holds, since a row leaves it null"]);
            }
            $nullable = $this->types->allowsNull($property);
        }
        if ($nullable && ! $mayBeLeftOut) {
            $schema = self::nullable($schema);
        }
        $description = $doc['description'] ?? '';
        if ($description !== '') {
            $schema['description'] = $description;
        }

        return $schema;
    }

    /**
     * The most items a list field holds, as its `maxItems`: what its `#[AtMost]` adds up to, or, for a list of
     * the includes of a record, the count of the record's includes, each named once.
     *
     * @param  array<string, mixed>  $schema  The field's schema, before null is allowed.
     * @return ?int Null where the field states no cap.
     *
     * @throws ContractError When a cap is declared on a field that is no list.
     */
    private static function capOf(\ReflectionProperty $property, array $schema, string $where): ?int
    {
        $declared = $property->getAttributes(AtMost::class);
        $isList = ($schema['type'] ?? null) === 'array';
        if ($declared !== []) {
            if (! $isList) {
                throw new ContractError(["{$where}: a cap of its items is declared on a list alone"]);
            }

            return $declared[0]->newInstance()->count();
        }
        $includes = $property->getAttributes(IncludeDependent::class);
        if ($includes !== [] && $isList) {
            return count($includes[0]->newInstance()->names::cases());
        }

        return null;
    }

    /**
     * The contract's types of a union of two or more of `string`, `int`, `float` and `bool`, perhaps with
     * null: a value of several plain types. `int` beside `float` is a number.
     *
     * @param  \ReflectionUnionType  $type  The union.
     * @return ?array{types: non-empty-list<string>, nullable: bool} Null when it is not such a union.
     */
    private function scalarUnion(\ReflectionUnionType $type): ?array
    {
        $names = array_map(static fn (\ReflectionType $part): string => $part instanceof \ReflectionNamedType ? $part->getName() : '', $type->getTypes());
        $others = array_values(array_filter($names, static fn (string $name): bool => $name !== 'null'));
        $types = self::scalarTypes($others);

        return $types === null ? null : ['types' => $types, 'nullable' => count($others) !== count($names)];
    }

    /**
     * The contract's types of two or more of `string`, `int`, `float` and `bool`, in that order, `int`
     * beside `float` a number.
     *
     * @param  list<string>  $names  The PHP type names, null taken out.
     * @return ?non-empty-list<string> Null when the names are not two or more such types.
     */
    private static function scalarTypes(array $names): ?array
    {
        if (count($names) < 2 || array_diff($names, ['string', 'int', 'float', 'bool']) !== []) {
            return null;
        }
        $types = [];
        if (in_array('string', $names, true)) {
            $types[] = 'string';
        }
        if (in_array('float', $names, true)) {
            $types[] = 'number';
        } elseif (in_array('int', $names, true)) {
            $types[] = 'integer';
        }
        if (in_array('bool', $names, true)) {
            $types[] = 'boolean';
        }

        return $types === [] ? null : $types;
    }

    /**
     * Whether a union is any JSON value: `array` beside one or more of `string`, `int`, `float`, `bool`,
     * `\stdClass` (a JSON object kept as one) and `null`, such as `string|int|bool|array|\stdClass|null`.
     *
     * @param  \ReflectionUnionType  $type  The union.
     */
    private static function isJsonValue(\ReflectionUnionType $type): bool
    {
        $names = array_map(static fn (\ReflectionType $part): string => $part instanceof \ReflectionNamedType ? $part->getName() : '', $type->getTypes());

        return in_array('array', $names, true) && count($names) > 1 && array_diff($names, ['string', 'int', 'float', 'bool', 'array', \stdClass::class, 'null']) === [];
    }

    /**
     * A property's native type, as a name and whether it may be null.
     *
     * @param  ?\ReflectionType  $type  The type.
     * @param  string  $where  The property, for an error.
     * @return array{0: string, 1: bool}
     *
     * @throws ContractError For no type, or a union other than one with null.
     */
    private function nativeType(?\ReflectionType $type, string $where): array
    {
        if ($type instanceof \ReflectionNamedType) {
            return [$type->getName(), $type->allowsNull() && $type->getName() !== 'null' && $type->getName() !== 'mixed'];
        }
        if ($type instanceof \ReflectionUnionType) {
            $names = array_map(static fn (\ReflectionType $part): string => $part instanceof \ReflectionNamedType ? $part->getName() : '', $type->getTypes());
            $others = array_values(array_filter($names, static fn (string $name): bool => $name !== 'null'));
            if (count($others) === 1 && count($names) === 2) {
                return [$others[0], true];
            }
        }
        throw new ContractError(["{$where}: declares no type an answer can carry; a value of several plain types is a union of string, int, float and bool"]);
    }

    /**
     * The schema of a type named by PHP: a scalar, an id, a moment, an enum or a resource class.
     *
     * @param  string  $name  The type's name.
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @param  string  $where  The property, for an error.
     * @return array<string, mixed>
     *
     * @throws ContractError For a type an answer cannot carry.
     */
    private function namedSchema(string $name, SchemaRegistry $registry, string $where): array
    {
        $scalar = ['string' => 'string', 'int' => 'integer', 'float' => 'number', 'bool' => 'boolean'][$name] ?? null;
        if ($scalar !== null) {
            return ['type' => $scalar];
        }
        if ($name === PublicId::class) {
            return SchemaRegistry::refTo(ContractFrame::ID_SCHEMA);
        }
        if ($name === \stdClass::class) {
            // A JSON object kept as one, whose properties the contract leaves to what the field holds.
            return ['type' => 'object', 'x-freeForm' => true, 'additionalProperties' => true];
        }
        if (! class_exists($name) && ! interface_exists($name)) {
            throw new ContractError(["{$where}: {$name} is not a type an answer can carry"]);
        }
        if (is_a($name, \DateTimeInterface::class, true)) {
            return ['type' => 'string', 'format' => 'date-time'];
        }
        if (is_a($name, \BackedEnum::class, true)) {
            return $this->enum($name, $registry);
        }
        if ($name === Page::class || is_a($name, \UnitEnum::class, true) || interface_exists($name)) {
            throw new ContractError(["{$where}: {$name} is not a type a field can carry"]);
        }

        return $this->resource($name, $registry);
    }

    /**
     * The schema of a type a doc comment declares: a list of something, or what PHP could name.
     *
     * @param  list<DocType>  $union  The alternatives, null taken out.
     * @param  \ReflectionClass<covariant object>  $context  The class it is written in.
     * @param  SchemaRegistry  $registry  Where named schemas go.
     * @param  string  $where  The property, for an error.
     * @return array<string, mixed>
     *
     * @throws ContractError When it is not one type or a union of plain types, or is an array that is not a
     *                       list.
     */
    private function docSchema(array $union, \ReflectionClass $context, SchemaRegistry $registry, string $where): array
    {
        $plain = array_filter($union, static fn (DocType $alternative): bool => $alternative->arguments === []);
        $scalars = count($plain) === count($union) ? self::scalarTypes(array_map(static fn (DocType $alternative): string => $alternative->name, $union)) : null;
        if ($scalars !== null) {
            // A value of several plain types, such as the values of array<string, string|float|bool>.
            return ['type' => $scalars];
        }
        if (count($union) !== 1) {
            throw new ContractError(["{$where}: an array declares its items with a doc comment, such as @param list<Plan> \$plans"]);
        }
        $type = $union[0];
        if ($type->name === 'list' && count($type->arguments) === 1) {
            $items = array_values(array_filter($type->arguments[0], static fn (DocType $alternative): bool => $alternative->name !== 'null'));
            $itemSchema = $this->docSchema($items, $context, $registry, $where);

            return ['type' => 'array', 'items' => count($items) === count($type->arguments[0]) ? $itemSchema : self::nullable($itemSchema)];
        }
        if ($type->name === 'array' && count($type->arguments) === 2 && DocType::unionText($type->arguments[0]) === 'string') {
            $values = $type->arguments[1];
            if (DocType::unionText($values) === 'mixed') {
                // array<string, mixed>: a free-form object, whose values the contract does not name.
                return ['type' => 'object', 'additionalProperties' => true];
            }
            $kept = array_values(array_filter($values, static fn (DocType $alternative): bool => $alternative->name !== 'null'));
            $valueSchema = $this->docSchema($kept, $context, $registry, $where);

            return ['type' => 'object', 'additionalProperties' => count($kept) === count($values) ? $valueSchema : self::nullable($valueSchema)];
        }
        if (in_array($type->name, ['array', 'list', 'mixed', 'object', 'true', 'false', 'null'], true) || $type->arguments !== []) {
            throw new ContractError(["{$where}: {$type->text()} is not a type an answer can carry; a list is list<Type>, a map array<string, Type>"]);
        }

        return $this->namedSchema($type->name, $registry, $where);
    }

    /**
     * Parse a doc type, as an error when it is not one.
     *
     * @param  string  $text  The type.
     * @param  \ReflectionClass<covariant object>  $context  The class it is written in.
     * @param  string  $where  What declares it, for an error.
     * @return list<DocType>
     *
     * @throws ContractError When the text is not a type the contract reads.
     */
    private function parse(string $text, \ReflectionClass $context, string $where): array
    {
        try {
            return $this->types->parse($text, $context);
        } catch (\InvalidArgumentException $exception) {
            throw new ContractError(["{$where}: ".$exception->getMessage()]);
        }
    }
}
