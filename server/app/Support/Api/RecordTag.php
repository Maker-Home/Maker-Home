<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\TextResource;
use App\Enums\Files\StoredFileType;
use App\Services\Contract\DeclaredTypes;
use App\Support\Contract\Derived;
use App\Support\Contract\IncludeDependent;
use App\Support\Contract\OutgoingWebhook;
use App\Support\Contract\OutgoingWebhooks;
use App\Support\Contract\ReadAlone;
use App\Support\Files\StoredFileDownload;
use App\Support\Refusal;
use Illuminate\Routing\Route;
use Illuminate\Routing\Router;
use Symfony\Component\HttpFoundation\Response;

/**
 * The version tag of a record, as one caller was given it (docs/design.md API-26, D314, P6): the one
 * place a tag is made, called by the answer writer alone ({@see ResponseWriter}).
 *
 * A tag is a mark of the shape it was made from, `r` for a read or a nested record and `l` for a row of a
 * page of a list (written without its fields read alone, {@see ReadAlone}), then the first 128 bits of the
 * SHA-256 of the record's fingerprint as 32 lowercase hex, the whole written as an HTTP entity-tag with its
 * quotes, unmarked (strong): `"r3f0c…"`. The fingerprint is the record's fields exactly as the writer
 * wrote them for that caller, encoded with {@see ResponseWriter::JSON_FLAGS}, without each field marked
 * {@see Derived} at every depth, each field marked {@see IncludeDependent}, and the `etag` of each nested
 * record, whose content stays in. It hashes what is in memory and reads nothing.
 *
 * Every record a read or a list answers carries a tag, the same wherever it stands: a read, a row, a
 * nested record, a record of an include, a record a refusal carries. A resource class carries one where it
 * has a public field `id`, or a key (a public field `key`, or the field the path parameter of its read
 * names, as `{lineType}` names a tax class's `lineType`), or where it is the answer of a read of one
 * record or the row of a list, read once from the return types of the controllers of the routes. The
 * field `etag` is written right after `id`, or right after the key, or first where the record has neither.
 * A page of a list carries none, whether it is a {@see Page} or a resource of its own whose field `items`
 * holds the list and that has no `id` or key; the items of such a list are records a list answers, and
 * carry a tag as those of a page do. A file carries none, whatever answers it: a resource that says what
 * type of file its bytes are ({@see StoredFileType}) is one, and the record that holds it names it. A
 * webhook's body carries none.
 *
 * One per process: what the reads answer is read the first time a record named by nothing of its own is
 * asked about, and once. The one the answer writer is given reads it from a map `mh api generate` writes from the routes'
 * controllers ({@see self::fromMap()}), so a request reflects no route; the contract's generator reads the
 * routes themselves ({@see self::fromRoutes()}), and a test fails where the committed map is not what the
 * routes give. A record named by an id or a key never asks.
 */
final class RecordTag
{
    /** The field a record carries its tag in. */
    public const string FIELD = 'etag';

    /** What the field is, as the contract describes it. */
    public const string DESCRIPTION = 'The record\'s version as this caller was given it, as an HTTP entity-tag: it changes when anything the caller is shown changes but a field worked out at each read, and a write that changes the record takes it back in If-Match.';

    /** The mark of a tag made from a read or a nested record. */
    public const string READ = 'r';

    /** The mark of a tag made from a row of a page of a list. */
    public const string ROW = 'l';

    /** How many hex digits of the hash a tag keeps: 128 bits. */
    private const int HEX_DIGITS = 32;

    /** A tag as this class writes it, as a regular expression the contract gives. */
    public const string PATTERN = '^"[rl][0-9a-f]{32}"$';

    /** @var array<class-string, string|false|null> Where each class asked about writes its tag: after the named field, first (null), or not at all (false). */
    private array $places = [];

    /** @var ?array<class-string, ?string> The classes the reads of one record and the rows of lists answer, each with the field its read's path names or null, once read. */
    private ?array $resources = null;

    /** @var ?array<class-string, true> The classes that are no answer and carry no tag, once read. */
    private ?array $untagged = null;

    /**
     * @param  ?\Closure(): array<class-string, ?string>  $readResources  Reads, once, the classes a read of one record or a row of
     *                                                                    a list answers, each with the field its read's path
     *                                                                    parameter names or null; null where no route is known.
     * @param  ?\Closure(): list<class-string>  $readUntagged  Reads, once, the classes that are no answer, a webhook's body;
     *                                                         null for none.
     */
    public function __construct(private ?\Closure $readResources = null, private ?\Closure $readUntagged = null) {}

    /**
     * A tag maker that reads what the application's routes answer the first time a record named by nothing
     * of its own is asked about, and the bodies of the webhooks the first time any record is: the one the
     * contract is generated with, so the contract and the map {@see self::fromMap()} reads are written
     * from the same routes.
     *
     * @param  Router  $router  The application's routes.
     * @param  OperationDeclarations  $declarations  Says which route is an operation.
     * @param  DeclaredTypes  $types  Reads the item of a page a list's controller declares.
     * @param  OutgoingWebhooks  $webhooks  The bodies of the calls the server makes, which are no answer.
     */
    public static function fromRoutes(Router $router, OperationDeclarations $declarations, DeclaredTypes $types, OutgoingWebhooks $webhooks): self
    {
        return new self(
            static fn (): array => self::getResources($router->getRoutes()->getRoutes(), $declarations, $types),
            static fn (): array => self::webhookBodies($webhooks),
        );
    }

    /**
     * A tag maker that reads the map of what the reads answer the first time a record named by nothing of
     * its own is asked about, and the bodies of the webhooks the first time any record is. The map is
     * generated from the routes by `mh api generate` ({@see self::getResources()}, {@see self::encodeResources()}),
     * so no request reads the routes.
     *
     * @param  string  $map  The generated map's path, a PHP file that returns it.
     * @param  OutgoingWebhooks  $webhooks  The bodies of the calls the server makes, which are no answer.
     */
    public static function fromMap(string $map, OutgoingWebhooks $webhooks): self
    {
        return new self(static function () use ($map): array {
            /** @var array<class-string, ?string> $resources */
            $resources = require $map;

            return $resources;
        }, static fn (): array => self::webhookBodies($webhooks));
    }

    /**
     * The classes of the bodies of the calls the server makes, which are no answer and carry no tag.
     *
     * @param  OutgoingWebhooks  $webhooks  The calls the server makes.
     * @return list<class-string>
     */
    private static function webhookBodies(OutgoingWebhooks $webhooks): array
    {
        return array_values(array_map(static fn (OutgoingWebhook $webhook): string => $webhook->body, $webhooks->all()));
    }

    /**
     * The classes the reads of one record and the rows of lists answer, each with the field its read's path
     * parameter names or null, read from the routes' controllers' return types, in the order of the classes'
     * names.
     *
     * @param  iterable<Route>  $routes  The application's routes.
     * @param  OperationDeclarations  $declarations  Says which route is an operation.
     * @param  DeclaredTypes  $types  Reads the item of a page a list's controller declares.
     * @return array<class-string, ?string>
     */
    public static function getResources(iterable $routes, OperationDeclarations $declarations, DeclaredTypes $types): array
    {
        $resources = [];
        foreach ($routes as $route) {
            if (! in_array('GET', $route->methods(), true) || ! $declarations->isOperation($route)) {
                continue;
            }
            foreach (self::answeredBy($route, $types) as $class => $page) {
                $parameters = $route->parameterNames();
                $last = $page || $parameters === [] ? null : $parameters[array_key_last($parameters)];
                $key = $last !== null && property_exists($class, $last) ? $last : null;
                $resources[$class] = $key ?? $resources[$class] ?? null;
                foreach (self::isList($class) ? self::listItems($class, $types) : [] as $item) {
                    $resources[$item] ??= null;
                }
            }
        }
        ksort($resources, SORT_STRING);

        return $resources;
    }

    /**
     * The generated map's text: a PHP file that returns what {@see self::getResources()} gave, the same bytes
     * for the same map.
     *
     * @param  array<class-string, ?string>  $resources  Each class with the field its read's path names or null.
     */
    public static function encodeResources(array $resources): string
    {
        $lines = [];
        foreach ($resources as $class => $key) {
            $lines[] = '    '.var_export($class, true).' => '.($key === null ? 'null' : var_export($key, true)).',';
        }

        return "<?php\n\ndeclare(strict_types=1);\n\n"
            ."// The resource classes the reads of one record and the rows of lists answer, each with the field its\n"
            ."// read's path names or null, for App\\Support\\Api\\RecordTag. Written by mh api generate from the\n"
            ."// routes, and never edited by hand.\n\n"
            ."return [\n".implode("\n", $lines).($lines === [] ? '' : "\n")."];\n";
    }

    /**
     * Where a resource of this class writes its tag: after the field named, first where the string is
     * empty, and null where it carries none.
     *
     * @param  class-string  $class  The resource's class.
     */
    public function place(string $class): ?string
    {
        if (! array_key_exists($class, $this->places)) {
            $this->places[$class] = $this->placeOf($class);
        }
        $place = $this->places[$class];

        return $place === false ? null : ($place ?? '');
    }

    /**
     * Whether a resource of this class carries a tag.
     *
     * @param  class-string  $class  The resource's class.
     */
    public function carries(string $class): bool
    {
        return $this->place($class) !== null;
    }

    /**
     * The tag of a record from its fingerprint's fields.
     *
     * @param  array<string, mixed>  $fingerprint  The record's fields as written, without what the tag leaves out.
     * @param  bool  $row  Whether it was written as a row of a page of a list.
     */
    public function tag(array $fingerprint, bool $row): string
    {
        $hash = substr(hash('sha256', json_encode((object) $fingerprint, ResponseWriter::JSON_FLAGS)), 0, self::HEX_DIGITS);

        return '"'.($row ? self::ROW : self::READ).$hash.'"';
    }

    /**
     * Whether a value is one tag exactly as this class writes it, its quotes and its mark included: what a
     * write takes back in `If-Match`. A weak tag, `*` or a list of tags is none.
     *
     * @param  string  $value  The value, as sent.
     */
    public static function isTag(string $value): bool
    {
        return preg_match('/'.self::PATTERN.'/D', $value) === 1;
    }

    /**
     * Whether a tag was made from a row of a page of a list, by its mark.
     *
     * @param  string  $tag  A tag, as {@see self::isTag()} takes it.
     */
    public static function isRowTag(string $tag): bool
    {
        return str_starts_with($tag, '"'.self::ROW);
    }

    /**
     * The fields of a record with its tag in its place.
     *
     * @param  class-string  $class  The resource's class, which carries a tag.
     * @param  array<string, mixed>  $fields  Its fields as written.
     * @param  string  $tag  Its tag.
     * @return array<string, mixed>
     */
    public function placed(string $class, array $fields, string $tag): array
    {
        $after = $this->place($class);
        if ($after === null) {
            return $fields;
        }
        if ($after === '' || ! array_key_exists($after, $fields)) {
            return [self::FIELD => $tag, ...$fields];
        }
        $placed = [];
        foreach ($fields as $name => $value) {
            $placed[$name] = $value;
            if ($name === $after) {
                $placed[self::FIELD] = $tag;
            }
        }

        return $placed;
    }

    /**
     * Where a class writes its tag, worked out once: the field it follows, null for first, false for none.
     *
     * @param  class-string  $class  The resource's class.
     */
    private function placeOf(string $class): string|false|null
    {
        if ($class === Page::class || ! class_exists($class) || self::isFile($class)) {
            return false;
        }
        $this->untagged ??= array_fill_keys($this->readUntagged === null ? [] : ($this->readUntagged)(), true);
        if (isset($this->untagged[$class])) {
            return false;
        }
        foreach (['id', 'key'] as $field) {
            if (self::hasField($class, $field)) {
                return $field;
            }
        }
        if (self::isList($class)) {
            return false;
        }
        // Only a record named by nothing of its own, or by its read's path, needs to know what the reads answer.
        $this->resources ??= $this->readResources === null ? [] : ($this->readResources)();
        if (! array_key_exists($class, $this->resources)) {
            return false;
        }
        $key = $this->resources[$class];

        return $key !== null && self::hasField($class, $key) ? $key : null;
    }

    /**
     * Whether a resource is a file: a public field that says what type of file its bytes are.
     *
     * @param  class-string  $class  The resource's class.
     */
    private static function isFile(string $class): bool
    {
        foreach ((new \ReflectionClass($class))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            $type = $property->getType();
            if (! $property->isStatic() && $type instanceof \ReflectionNamedType && $type->getName() === StoredFileType::class) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether a resource is a list of its own: a field `items`, and no `id` or `key`.
     *
     * @param  class-string  $class  The resource's class.
     */
    private static function isList(string $class): bool
    {
        return self::hasField($class, 'items') && ! self::hasField($class, 'id') && ! self::hasField($class, 'key');
    }

    /**
     * The classes of the items a list of its own declares for its field `items`, `list<Item>`.
     *
     * @param  class-string  $class  The list's class.
     * @param  DeclaredTypes  $types  Reads the field's doc type.
     * @return list<class-string>
     */
    private static function listItems(string $class, DeclaredTypes $types): array
    {
        $property = new \ReflectionProperty($class, 'items');
        $doc = $types->property($property);
        $constructor = $property->getDeclaringClass()->getConstructor();
        if ($doc === null && $constructor !== null && $property->isPromoted()) {
            $doc = $types->parameter($constructor, 'items');
        }
        if ($doc === null) {
            return [];
        }
        try {
            $union = $types->parse($doc['type'], $property->getDeclaringClass());
        } catch (\InvalidArgumentException) {
            return [];
        }
        $items = [];
        foreach ($union as $alternative) {
            if ($alternative->name === 'list' && count($alternative->arguments) === 1) {
                foreach ($alternative->arguments[0] as $item) {
                    if (! $item->isKeyword() && class_exists($item->name)) {
                        $items[] = $item->name;
                    }
                }
            }
        }

        return $items;
    }

    /**
     * Whether a class has a public field of this name, not static.
     *
     * @param  class-string  $class  The class.
     * @param  string  $field  The field.
     */
    private static function hasField(string $class, string $field): bool
    {
        if (! property_exists($class, $field)) {
            return false;
        }
        $property = new \ReflectionProperty($class, $field);

        return $property->isPublic() && ! $property->isStatic();
    }

    /**
     * The resource classes a read answers, read from its controller's return type: each with whether it
     * is the row of a page of a list. A refusal, a file, a text document, a document served whole and a
     * plugin's own body are no record.
     *
     * @param  Route  $route  The read's route.
     * @param  DeclaredTypes  $types  Reads the item of a page its doc comment declares.
     * @return array<class-string, bool>
     */
    private static function answeredBy(Route $route, DeclaredTypes $types): array
    {
        $controller = $route->getControllerClass();
        if (! is_string($controller) || ! class_exists($controller) || ! method_exists($controller, '__invoke')) {
            return [];
        }
        $invoke = new \ReflectionMethod($controller, '__invoke');
        $returned = $invoke->getReturnType();
        $answered = [];
        foreach ($returned instanceof \ReflectionUnionType ? $returned->getTypes() : [$returned] as $one) {
            if (! $one instanceof \ReflectionNamedType || $one->isBuiltin()) {
                continue;
            }
            $name = $one->getName();
            if ($name === Page::class) {
                foreach (self::pageItems($invoke, $types) as $item) {
                    $answered[$item] = true;
                }

                continue;
            }
            if (in_array($name, [Refusal::class, RefusalResponse::class, StoredFileDownload::class, ServedDocument::class, OpaqueResponse::class], true)
                || is_a($name, TextResource::class, true) || is_a($name, Response::class, true) || ! class_exists($name)) {
                continue;
            }
            $answered[$name] = false;
        }

        return $answered;
    }

    /**
     * The item classes of a page a list's controller declares in its doc comment, `Page<Item>`.
     *
     * @param  \ReflectionMethod  $invoke  The controller's `__invoke`.
     * @param  DeclaredTypes  $types  Reads its doc comment.
     * @return list<class-string>
     */
    private static function pageItems(\ReflectionMethod $invoke, DeclaredTypes $types): array
    {
        $doc = $types->returned($invoke);
        if ($doc === null) {
            return [];
        }
        try {
            $union = $types->parse($doc, $invoke->getDeclaringClass());
        } catch (\InvalidArgumentException) {
            return [];
        }
        $items = [];
        foreach ($union as $alternative) {
            if ($alternative->name === Page::class && count($alternative->arguments) === 1) {
                foreach ($alternative->arguments[0] as $item) {
                    if (! $item->isKeyword() && class_exists($item->name)) {
                        $items[] = $item->name;
                    }
                }
            }
        }

        return $items;
    }
}
