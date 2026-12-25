<?php

declare(strict_types=1);

namespace Tests\Support\Standards;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Facade;
use PhpParser\Node;
use PhpParser\NodeFinder;
use PhpParser\NodeVisitorAbstract;

/**
 * Walks one parsed file for {@see StandardsChecker} and collects what breaks a rule. Names are already
 * resolved, so `Log::info()` under `use Illuminate\Support\Facades\Log` is seen as the facade.
 */
final class StandardsVisitor extends NodeVisitorAbstract
{
    /** Laravel's helper functions that reach the container or the request, allowed in wiring only. */
    private const array HELPERS = [
        '__', 'abort', 'abort_if', 'abort_unless', 'action', 'app', 'app_path', 'asset', 'auth', 'back', 'base_path',
        'bcrypt', 'broadcast', 'cache', 'config', 'config_path', 'context', 'cookie', 'csrf_field', 'csrf_token',
        'database_path', 'decrypt', 'defer', 'dispatch', 'dispatch_sync', 'encrypt', 'event', 'fake', 'info', 'lang_path',
        'logger', 'logs', 'method_field', 'now', 'old', 'policy', 'public_path', 'redirect', 'report', 'report_if',
        'report_unless', 'request', 'rescue', 'resolve', 'resource_path', 'response', 'route', 'secure_asset',
        'secure_url', 'session', 'storage_path', 'to_route', 'today', 'trans', 'trans_choice', 'url', 'validator', 'view',
    ];

    /** The process environment's own readers. */
    private const array ENVIRONMENT_FUNCTIONS = ['getenv', 'putenv'];

    /** Classes whose use for stored data is banned: the encrypted casts and Laravel's encrypter facade. */
    private const array ENCRYPTION_CLASSES = [
        'Illuminate\Support\Facades\Crypt',
        'Crypt',
        'Illuminate\Database\Eloquent\Casts\AsEncryptedArrayObject',
        'Illuminate\Database\Eloquent\Casts\AsEncryptedCollection',
    ];

    /** The connection's methods that hand out or replace its database driver handle. */
    private const array DRIVER_METHODS = ['getpdo', 'getrawpdo', 'getreadpdo', 'getrawreadpdo', 'setpdo', 'setreadpdo'];

    /** The driver's own classes, which open a connection the write guard never sees. */
    private const array DRIVER_CLASSES = ['pdo', 'pdo\\pgsql'];

    /** The mark of an entry of a fixed catalogue that a path may name, which the step for a path's records passes over. */
    private const string CATALOGUE_ENTRY = 'App\\Contracts\\CatalogueEntryInPath';

    /** The one namespace whose enums may carry that mark: the catalogues'. */
    private const string CATALOGUE_NAMESPACE = 'App\\Enums\\Catalogue\\';

    /** The folder under the server whose code alone may reach the database driver: the audit path's own. */
    private const string DRIVER_ALLOWED = 'server/app/Services/Audit/';

    /** The scope step, whose own test of a token's declared scopes only it and {@see self::SCOPE_TEST_HOMES} ask. */
    private const string SCOPE_STEP = 'App\\Http\\Middleware\\CheckScope';

    /** The files that may ask the scope step's own test: the step, and the one test of a narrowed token's choice. */
    private const array SCOPE_TEST_HOMES = ['server/app/Http/Middleware/CheckScope.php', 'server/app/Support/Api/TokenChoice.php'];

    /** PHPUnit's lifecycle methods, which need no doc comment. */
    private const array LIFECYCLE = ['setUp', 'tearDown', 'setUpBeforeClass', 'tearDownAfterClass'];

    /**
     * The attribute Laravel offers in place of each property a class would otherwise override untyped,
     * read from where the framework reads each attribute: by the base class it applies under, then the
     * property's name. `*` is any class: the queue's attributes, read from a job, a listener, a mail or a
     * notification, none of which has a base class of Laravel's.
     *
     * @var array<string, array<string, string>>
     */
    public const array ATTRIBUTES = [
        'Illuminate\Console\Command' => [
            'signature' => 'Illuminate\Console\Attributes\Signature',
            'name' => 'Illuminate\Console\Attributes\Signature',
            'description' => 'Illuminate\Console\Attributes\Description',
            'help' => 'Illuminate\Console\Attributes\Help',
            'hidden' => 'Illuminate\Console\Attributes\Hidden',
            'aliases' => 'Illuminate\Console\Attributes\Aliases',
        ],
        'Illuminate\Database\Eloquent\Model' => [
            'table' => 'Illuminate\Database\Eloquent\Attributes\Table',
            'primaryKey' => 'Illuminate\Database\Eloquent\Attributes\Table',
            'keyType' => 'Illuminate\Database\Eloquent\Attributes\Table',
            'incrementing' => 'Illuminate\Database\Eloquent\Attributes\WithoutIncrementing',
            'timestamps' => 'Illuminate\Database\Eloquent\Attributes\WithoutTimestamps',
            'dateFormat' => 'Illuminate\Database\Eloquent\Attributes\DateFormat',
            'connection' => 'Illuminate\Database\Eloquent\Attributes\Connection',
            'fillable' => 'Illuminate\Database\Eloquent\Attributes\Fillable',
            'guarded' => 'Illuminate\Database\Eloquent\Attributes\Guarded',
            'hidden' => 'Illuminate\Database\Eloquent\Attributes\Hidden',
            'visible' => 'Illuminate\Database\Eloquent\Attributes\Visible',
            'appends' => 'Illuminate\Database\Eloquent\Attributes\Appends',
            'touches' => 'Illuminate\Database\Eloquent\Attributes\Touches',
        ],
        'Illuminate\Database\Eloquent\Factories\Factory' => [
            'model' => 'Illuminate\Database\Eloquent\Factories\Attributes\UseModel',
        ],
        'Illuminate\Foundation\Http\FormRequest' => [
            'stopOnFirstFailure' => 'Illuminate\Foundation\Http\Attributes\StopOnFirstFailure',
            'redirect' => 'Illuminate\Foundation\Http\Attributes\RedirectTo',
            'redirectRoute' => 'Illuminate\Foundation\Http\Attributes\RedirectToRoute',
            'errorBag' => 'Illuminate\Foundation\Http\Attributes\ErrorBag',
        ],
        'Illuminate\Http\Resources\Json\ResourceCollection' => [
            'collects' => 'Illuminate\Http\Resources\Attributes\Collects',
        ],
        'Illuminate\Foundation\Testing\TestCase' => [
            'seeder' => 'Illuminate\Foundation\Testing\Attributes\Seeder',
            'seed' => 'Illuminate\Foundation\Testing\Attributes\Seed',
        ],
        '*' => [
            'tries' => 'Illuminate\Queue\Attributes\Tries',
            'timeout' => 'Illuminate\Queue\Attributes\Timeout',
            'backoff' => 'Illuminate\Queue\Attributes\Backoff',
            'maxExceptions' => 'Illuminate\Queue\Attributes\MaxExceptions',
            'failOnTimeout' => 'Illuminate\Queue\Attributes\FailOnTimeout',
            'deleteWhenMissingModels' => 'Illuminate\Queue\Attributes\DeleteWhenMissingModels',
            'countCrashesAsExceptions' => 'Illuminate\Queue\Attributes\CountCrashesAsExceptions',
            'uniqueFor' => 'Illuminate\Queue\Attributes\UniqueFor',
            'debounceFor' => 'Illuminate\Queue\Attributes\DebounceFor',
        ],
    ];

    /** @var list<Finding> */
    private array $findings = [];

    /** @var list<string> The classes and functions the walk is inside, innermost last. */
    private array $scope = [];

    /** @var list<?string> The parent class of each class the walk is inside, innermost last. */
    private array $parents = [];

    /** @var array<string, array{file: string, methods: array<string, bool>}> Each trait declared, by name: its file and, for each method it supplies, whether it carries #[\Override]. */
    private array $traits = [];

    /** @var list<array{class: string, parent: ?string, interfaces: list<string>, traits: list<string>, methods: list<string>}> Each class or enum that uses a trait. */
    private array $traitUsers = [];

    /**
     * @param  string  $relative  The file's path from the repository's root.
     * @param  PathType  $type  What type of place the file is.
     * @param  ClassesAsked  $asked  Where each class a rule asks about is noted, since a finding that rests on
     *                               another class's file is kept only while that file is as it was.
     */
    public function __construct(
        private readonly string $relative,
        private readonly PathType $type,
        private readonly ClassesAsked $asked = new ClassesAsked,
    ) {}

    /**
     * What the walk found.
     *
     * @return list<Finding>
     */
    public function findings(): array
    {
        return $this->findings;
    }

    /**
     * Each trait the file declares, by name: its file and, for each method it supplies that is not
     * private, whether that method carries `#[\Override]`.
     *
     * @return array<string, array{file: string, methods: array<string, bool>}>
     */
    public function traits(): array
    {
        return $this->traits;
    }

    /**
     * Each class or enum the file declares that uses a trait: its name, its parent, its PHP interfaces, the
     * traits it uses and the methods it declares itself, every name resolved.
     *
     * @return list<array{class: string, parent: ?string, interfaces: list<string>, traits: list<string>, methods: list<string>}>
     */
    public function traitUsers(): array
    {
        return $this->traitUsers;
    }

    /**
     * Check one node on the way in.
     *
     * @param  Node  $node  The node.
     */
    #[\Override]
    public function enterNode(Node $node): null
    {
        if ($this->guardsRosterTypes()) {
            $this->checkRosterTypeKey($node);
        }
        if ($node instanceof Node\Stmt\ClassLike) {
            $this->enterClass($node);
        } elseif ($node instanceof Node\Stmt\ClassMethod) {
            $this->checkFunction($node, $node->name->toString(), true);
            $this->scope[] = $node->name->toString().'()';
        } elseif ($node instanceof Node\Stmt\Function_) {
            $this->checkFunction($node, $node->name->toString(), false);
            $this->scope[] = $node->name->toString().'()';
        } elseif ($node instanceof Node\Expr\Closure || $node instanceof Node\Expr\ArrowFunction) {
            $this->checkClosure($node);
        } elseif ($node instanceof Node\Stmt\Property) {
            $this->checkProperty($node);
        } elseif ($node instanceof Node\Stmt\ClassConst && $node->type === null) {
            foreach ($node->consts as $constant) {
                $this->report('constantType', $constant->name->toString().' declares no type');
            }
        } elseif ($node instanceof Node\Stmt\Use_ || $node instanceof Node\Stmt\GroupUse) {
            $this->checkImport($node);
        } elseif ($node instanceof Node\Expr\StaticCall) {
            $this->checkStaticCall($node);
            $this->checkDriverClass($node->class);
        } elseif ($node instanceof Node\Expr\FuncCall) {
            $this->checkFunctionCall($node);
            if ($node->name instanceof Node\Name && str_starts_with(strtolower($node->name->getLast()), 'pg_') && $this->guardsTheDriver()) {
                $this->report('databaseDriver', $node->name->getLast().'() reaches the database around the write guard; only the audit path may');
            }
        } elseif ($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\NullsafeMethodCall) {
            if ($node->name instanceof Node\Identifier && in_array($node->name->toLowerString(), self::DRIVER_METHODS, true) && $this->guardsTheDriver()) {
                $this->report('databaseDriver', $node->name->toString().'() hands out the driver handle, which goes around the write guard; only the audit path may');
            }
        } elseif ($node instanceof Node\Expr\New_) {
            $this->checkDriverClass($node->class);

        } elseif ($node instanceof Node\Expr\Variable && in_array($node->name, ['_ENV', '_SERVER'], true)) {
            if (! $this->mayReadTheProcessEnvironment()) {
                $this->report('environment', '$'.$node->name.' is read in config/ only');
            }
        } elseif ($node instanceof Node\Scalar\String_ && preg_match('/^encrypted(:.*)?$/', $node->value) === 1) {
            $this->report('encryptedCast', "the '{$node->value}' cast; stored data uses the keyring");
        } elseif ($node instanceof Node\Attribute && $this->resolvedName($node->name) === 'Illuminate\Database\Eloquent\Attributes\UsePolicy') {
            $this->report('policy', 'a policy is named; one permission function answers every question');
        } elseif ($node instanceof Node\Expr\ClassConstFetch && $node->class instanceof Node\Name
            && in_array($this->resolvedName($node->class), self::ENCRYPTION_CLASSES, true)) {
            $this->report('encryptedCast', $this->resolvedName($node->class).' is not used; stored data uses the keyring');
        }

        return null;
    }

    /**
     * Leave a class or function's scope.
     *
     * @param  Node  $node  The node.
     */
    #[\Override]
    public function leaveNode(Node $node): null
    {
        if ($node instanceof Node\Stmt\ClassLike || $node instanceof Node\Stmt\ClassMethod || $node instanceof Node\Stmt\Function_) {
            array_pop($this->scope);
        }
        if ($node instanceof Node\Stmt\ClassLike) {
            array_pop($this->parents);
            $this->keepTraitDetails($node);
        }

        return null;
    }

    /**
     * Enter a class, PHP interface, trait or enum: the policy rule, and its parent for the property rule.
     *
     * @param  Node\Stmt\ClassLike  $class  The class.
     */
    private function enterClass(Node\Stmt\ClassLike $class): void
    {
        $name = $class->name?->toString() ?? 'class@anonymous';
        $this->scope[] = $name;
        $parent = $class instanceof Node\Stmt\Class_ && $class->extends !== null ? $this->resolvedName($class->extends) : null;
        $this->parents[] = $parent;
        if (str_ends_with($name, 'Policy') || str_contains($this->relative, '/app/Policies/')) {
            $this->report('policy', 'a policy class; one permission function answers every question');
        }
        $this->catalogueEntryRule($class);
    }

    /**
     * The rule of the mark for an entry of a fixed catalogue: only an enum under `App\Enums\Catalogue`
     * carries {@see self::CATALOGUE_ENTRY}, by implementing it, since the step that asks about a path's
     * records passes over whatever carries it. A class, a PHP interface that extends it, or an enum
     * elsewhere is a finding.
     *
     * @param  Node\Stmt\ClassLike  $class  The class.
     */
    private function catalogueEntryRule(Node\Stmt\ClassLike $class): void
    {
        $marks = match (true) {
            $class instanceof Node\Stmt\Class_, $class instanceof Node\Stmt\Enum_ => $class->implements,
            $class instanceof Node\Stmt\Interface_ => $class->extends,
            default => [],
        };
        $marked = array_filter($marks, fn (Node\Name $mark): bool => $this->resolvedName($mark) === self::CATALOGUE_ENTRY);
        if ($marked === []) {
            return;
        }
        $fullName = $class->namespacedName?->toString() ?? '';
        if (! $class instanceof Node\Stmt\Enum_ || ! str_starts_with($fullName, self::CATALOGUE_NAMESPACE) || substr_count($fullName, '\\') !== substr_count(self::CATALOGUE_NAMESPACE, '\\')) {
            $this->report('catalogueEntry', 'only an enum of App\\Enums\\Catalogue is an entry of a fixed catalogue in a path; the step that asks about a path\'s records passes it over');
        }
    }

    /**
     * Keep what the trait rule needs of a class, PHP interface, trait or enum, on the way out, once the walk
     * has resolved every name inside it: a trait's methods, or the traits a class or enum uses.
     *
     * @param  Node\Stmt\ClassLike  $class  The class.
     */
    private function keepTraitDetails(Node\Stmt\ClassLike $class): void
    {
        $parent = $class instanceof Node\Stmt\Class_ && $class->extends !== null ? $this->resolvedName($class->extends) : null;
        $fullName = $class->namespacedName?->toString() ?? $class->name?->toString() ?? 'class@anonymous';
        if ($class instanceof Node\Stmt\Trait_) {
            $methods = [];
            foreach ($class->getMethods() as $method) {
                if (! $method->isPrivate()) {
                    $methods[$method->name->toString()] = $this->carriesOverride($method);
                }
            }
            $this->traits[$fullName] = ['file' => $this->relative, 'methods' => $methods];
        } elseif (($class instanceof Node\Stmt\Class_ || $class instanceof Node\Stmt\Enum_) && $class->getTraitUses() !== []) {
            $traits = [];
            foreach ($class->getTraitUses() as $use) {
                foreach ($use->traits as $trait) {
                    $traits[] = $this->resolvedName($trait);
                }
            }
            $this->traitUsers[] = [
                'class' => $fullName,
                'parent' => $parent,
                'interfaces' => array_values(array_map(fn (Node\Name $interface): string => $this->resolvedName($interface), $class->implements)),
                'traits' => $traits,
                'methods' => array_map(static fn (Node\Stmt\ClassMethod $method): string => $method->name->toString(), $class->getMethods()),
            ];
        }
    }

    /**
     * Whether a method carries `#[\Override]`.
     *
     * @param  Node\Stmt\ClassMethod  $method  The method.
     */
    private function carriesOverride(Node\Stmt\ClassMethod $method): bool
    {
        foreach ($method->attrGroups as $group) {
            foreach ($group->attrs as $attribute) {
                if ($this->resolvedName($attribute->name) === 'Override') {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The rules every function and method keeps.
     *
     * @param  Node\Stmt\ClassMethod|Node\Stmt\Function_  $function  The function.
     * @param  string  $name  Its name.
     * @param  bool  $isMethod  Whether it is a method.
     */
    private function checkFunction(Node\Stmt\ClassMethod|Node\Stmt\Function_ $function, string $name, bool $isMethod): void
    {
        $label = $name.'()';
        $isTest = $isMethod && $this->isInTests()
            && (str_starts_with($name, 'test') || in_array($name, self::LIFECYCLE, true));
        if ($function->getDocComment() === null && ! $isTest) {
            $this->report('phpdoc', $label.' has no doc comment', $label);
        }
        foreach ($function->params as $parameter) {
            if (! $parameter->var instanceof Node\Expr\Variable || ! is_string($parameter->var->name)) {
                continue;
            }
            $variable = $parameter->var->name;
            if ($parameter->type === null) {
                $this->report('paramType', '$'.$variable.' has no type', $label);
            } elseif ($parameter->type instanceof Node\Identifier && $parameter->type->toLowerString() === 'mixed'
                && ! self::docSaysParameter($function->getDocComment()?->getText() ?? '', $variable)) {
                $this->report('mixedType', '$'.$variable.' is mixed and no @param line says what it really is', $label);
            }
        }
        if ($function->returnType === null && ! in_array($name, ['__construct', '__destruct'], true)) {
            $this->report('returnType', $label.' declares no return type', $label);
        }
    }

    /**
     * A closure or an arrow function needs no doc comment, but every parameter and its return are typed.
     * An arrow function cannot return `void`, so work that returns nothing is a full closure.
     *
     * @param  Node\Expr\Closure|Node\Expr\ArrowFunction  $closure  The closure.
     */
    private function checkClosure(Node\Expr\Closure|Node\Expr\ArrowFunction $closure): void
    {
        $label = $closure instanceof Node\Expr\ArrowFunction ? 'an arrow function' : 'a closure';
        foreach ($closure->params as $parameter) {
            if ($parameter->type === null && $parameter->var instanceof Node\Expr\Variable && is_string($parameter->var->name)) {
                $this->report('paramType', '$'.$parameter->var->name.' of '.$label.' on line '.$closure->getStartLine().' has no type');
            }
        }
        if ($closure->returnType === null) {
            $this->report('returnType', $label.' on line '.$closure->getStartLine().' declares no return type');
        }
    }

    /**
     * Every property is typed. Where Laravel offers an attribute in place of the property, the attribute
     * is used; an untyped property is allowed only where a parent declares it untyped and there is no
     * attribute, and then its doc comment gives the type: an `@var` followed by a type, not by the
     * variable or by the comment's end.
     *
     * @param  Node\Stmt\Property  $property  The property.
     */
    private function checkProperty(Node\Stmt\Property $property): void
    {
        if ($property->type !== null) {
            return;
        }
        $parent = end($this->parents) ?: null;
        foreach ($property->props as $declared) {
            $name = $declared->name->toString();
            $attribute = $this->attributeFor($parent, $name);
            if ($attribute !== null) {
                $this->report('propertyType', '$'.$name.' has no type; use #['.$attribute.'] on the class in its place');
            } elseif ($parent === null || ! $this->parentHasUntypedProperty($parent, $name)) {
                $this->report('propertyType', '$'.$name.' has no type');
            } elseif (preg_match('/@var\s+[\\\\?A-Za-z(]/', $property->getDocComment()?->getText() ?? '') !== 1) {
                $this->report('propertyType', '$'.$name.' redeclares an untyped property of '.$parent.'; its doc comment gives its type (@var)');
            }
        }
    }

    /**
     * The attribute Laravel offers in place of a property, for a class with this parent.
     *
     * @param  ?string  $parent  The class's parent, resolved, or null when it has none.
     * @param  string  $property  The property's name.
     * @return ?string The attribute's class, or null when Laravel offers none.
     */
    public function attributeFor(?string $parent, string $property): ?string
    {
        foreach (self::ATTRIBUTES as $base => $attributes) {
            if ($base === '*' || ! array_key_exists($property, $attributes)) {
                continue;
            }
            if ($parent !== null && ($parent === $base || ($this->asked->exists($parent) && is_subclass_of($parent, $base)))) {
                return $attributes[$property];
            }
        }

        return self::ATTRIBUTES['*'][$property] ?? null;
    }

    /**
     * Whether a doc comment has an `@param` line for the parameter that gives its real type: a type that
     * is something other than `mixed` once a leading `?`, `null` and `mixed` are taken out. Words alone do
     * not stand in for a type.
     *
     * @param  string  $docComment  The function's doc comment, or empty.
     * @param  string  $variable  The parameter's name, without the `$`.
     */
    private static function docSaysParameter(string $docComment, string $variable): bool
    {
        if (preg_match('/@param\s+(.+?)\s+(?:\.\.\.)?\$'.preg_quote($variable, '/').'\b/m', $docComment, $line) !== 1) {
            return false;
        }
        $type = ltrim(trim($line[1]), '?');
        foreach (self::typeAlternatives($type) as $alternative) {
            if (! in_array(strtolower(ltrim($alternative, '?\\')), ['', 'null', 'mixed'], true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The alternatives of a doc comment's type, split at each `|` that is not inside `<>`, `()`, `{}` or
     * `[]`, so `array<string, int|null>|string` is two.
     *
     * @param  string  $type  The type as written.
     * @return list<string>
     */
    private static function typeAlternatives(string $type): array
    {
        $alternatives = [];
        $depth = 0;
        $current = '';
        foreach (str_split($type) as $character) {
            if (in_array($character, ['<', '(', '{', '['], true)) {
                $depth++;
            } elseif (in_array($character, ['>', ')', '}', ']'], true)) {
                $depth = max(0, $depth - 1);
            }
            if ($character === '|' && $depth === 0) {
                $alternatives[] = trim($current);
                $current = '';
            } else {
                $current .= $character;
            }
        }
        $alternatives[] = trim($current);

        return $alternatives;
    }

    /**
     * An imported facade, outside wiring.
     *
     * @param  Node\Stmt\Use_|Node\Stmt\GroupUse  $import  The `use` statement.
     */
    private function checkImport(Node\Stmt\Use_|Node\Stmt\GroupUse $import): void
    {
        $prefix = $import instanceof Node\Stmt\GroupUse ? $import->prefix->toString().'\\' : '';
        foreach ($import->uses as $use) {
            $imported = $prefix.$use->name->toString();
            if (in_array($imported, self::ENCRYPTION_CLASSES, true)) {
                $this->report('encryptedCast', $imported.' is not used; stored data uses the keyring');
            }
            if (! $this->type->allowsFacades() && str_starts_with($imported, 'Illuminate\Support\Facades\\')) {
                $this->report('facade', $imported.' is used in wiring only; take the service by constructor');
            }
        }
    }

    /**
     * A static call: a facade outside wiring, a model's query outside the services, a gate definition.
     *
     * @param  Node\Expr\StaticCall  $call  The call.
     */
    private function checkStaticCall(Node\Expr\StaticCall $call): void
    {
        if (! $call->class instanceof Node\Name) {
            return;
        }
        $class = $this->resolvedName($call->class);
        $method = $call->name instanceof Node\Identifier ? $call->name->toString() : '';
        $isFacade = str_starts_with($class, 'Illuminate\Support\Facades\\') || array_key_exists($class, Facade::defaultAliases()->all());
        if ($isFacade && ! $this->type->allowsFacades()) {
            $this->report('facade', $class.'::'.$method.'() is used in wiring only; take the service by constructor');
        }
        if (in_array($class, ['Illuminate\Support\Facades\Gate', 'Gate'], true) && in_array($method, ['define', 'policy', 'resource', 'guessPolicyNamesUsing'], true)) {
            $this->report('policy', 'Gate::'.$method.'(); one permission function answers every question');
        }
        if ($class === self::SCOPE_STEP && $method === 'admits' && $this->guardsRosterTypes() && ! in_array($this->relative, self::SCOPE_TEST_HOMES, true)) {
            $this->report('scopeTest', self::SCOPE_STEP.'::admits() is asked by the scope step and TokenChoice alone; a service asks TokenChoice::admits()');
        }
        if (in_array($class, ['self', 'static', 'parent'], true) || $this->type === PathType::Services) {
            return;
        }
        if ($this->asked->exists($class) && is_subclass_of($class, Model::class)) {
            $this->report('modelQuery', $class.'::'.$method.'() is called under app/Services/ only');
        }
    }

    /**
     * A connection made with the driver's own classes (`new PDO`, `PDO::connect()`, `Pdo\Pgsql`), outside
     * the audit path.
     *
     * @param  Node\Expr|Node\Name|Node\Stmt\Class_  $class  What is made or called.
     */
    private function checkDriverClass(Node\Expr|Node\Name|Node\Stmt\Class_ $class): void
    {
        if ($class instanceof Node\Name && in_array(strtolower($this->resolvedName($class)), self::DRIVER_CLASSES, true) && $this->guardsTheDriver()) {
            $this->report('databaseDriver', $this->resolvedName($class).' opens the database around the write guard; only the audit path may');
        }
    }

    /**
     * Whether this file is server code that must not branch on a roster type's key: under the server's
     * `app/`, `plugins/` or `database/fixtures/`. The tests are free to.
     */
    private function guardsRosterTypes(): bool
    {
        foreach (['server/app/', 'server/plugins/', 'server/database/fixtures/'] as $place) {
            if (str_starts_with($this->relative, $place)) {
                return true;
            }
        }

        return false;
    }

    /**
     * A roster type's key compared with a literal: `===`, `!==`, `==` or `!=`
     * with a quoted key or a constant of the roster types, a `match` or a `switch` on one, `in_array()` of
     * one, or a query's `where` on its column. A roster type is declared with its key, by
     * `new RosterType(...)`, only in a service provider.
     *
     * @param  Node  $node  The node.
     */
    private function checkRosterTypeKey(Node $node): void
    {
        $found = false;
        if ($node instanceof Node\Expr\BinaryOp\Identical || $node instanceof Node\Expr\BinaryOp\NotIdentical
            || $node instanceof Node\Expr\BinaryOp\Equal || $node instanceof Node\Expr\BinaryOp\NotEqual) {
            $found = (self::namesRosterType($node->left) && self::isKeyLiteral($node->right))
                || (self::namesRosterType($node->right) && self::isKeyLiteral($node->left));
        } elseif ($node instanceof Node\Expr\Match_ || $node instanceof Node\Stmt\Switch_) {
            $found = self::namesRosterType($node->cond);
        } elseif ($node instanceof Node\Expr\FuncCall && $node->name instanceof Node\Name && in_array(strtolower($node->name->getLast()), ['in_array', 'array_search'], true)) {
            $arguments = $node->getArgs();
            $found = isset($arguments[0]) && self::namesRosterType($arguments[0]->value);
        } elseif (($node instanceof Node\Expr\MethodCall || $node instanceof Node\Expr\StaticCall) && $node->name instanceof Node\Identifier
            && in_array(strtolower($node->name->toString()), ['where', 'wherein', 'wherenot', 'wherenotin', 'orwhere'], true)) {
            $arguments = $node->getArgs();
            $found = isset($arguments[0]) && $arguments[0]->value instanceof Node\Scalar\String_ && self::namesRosterType($arguments[0]->value);
        } elseif ($node instanceof Node\Expr\New_ && $node->class instanceof Node\Name && $this->resolvedName($node->class) === 'App\\Support\\Sessions\\RosterType'
            && ! str_ends_with($this->relative, 'ServiceProvider.php')) {
            $this->report('rosterTypeKey', 'a roster type is declared in a service provider alone');

            return;
        }
        if ($found) {
            $this->report('rosterTypeKey', 'a roster type\'s key is compared with a literal; no rule of the server branches on one');
        }
    }

    /**
     * Whether an expression names a roster type: a variable, property, method, array key, column or
     * constant whose name holds `rosterType` or `roster_type`, in any case.
     *
     * @param  Node  $expression  The expression.
     */
    private static function namesRosterType(Node $expression): bool
    {
        $names = [];
        if ($expression instanceof Node\Scalar\String_) {
            $names[] = $expression->value;
        }
        foreach ((new NodeFinder)->find($expression, static fn (Node $part): bool => true) as $part) {
            if ($part instanceof Node\Identifier) {
                $names[] = $part->toString();
            } elseif ($part instanceof Node\Expr\Variable && is_string($part->name)) {
                $names[] = $part->name;
            } elseif ($part instanceof Node\Expr\ArrayDimFetch && $part->dim instanceof Node\Scalar\String_) {
                $names[] = $part->dim->value;
            }
        }
        foreach ($names as $name) {
            if (str_contains(strtolower(str_replace('_', '', $name)), 'rostertype')) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether an expression is a literal a key could be: a quoted string, or a constant of the roster types.
     *
     * @param  Node  $expression  The expression.
     */
    private static function isKeyLiteral(Node $expression): bool
    {
        return $expression instanceof Node\Scalar\String_
            || ($expression instanceof Node\Expr\ClassConstFetch && $expression->class instanceof Node\Name && str_ends_with($expression->class->getLast(), 'RosterTypes'));
    }

    /**
     * Whether this file is code that must not reach the database driver: under the server's `app/` or
     * `plugins/`, but for the audit path's own services. The tests are free to.
     */
    private function guardsTheDriver(): bool
    {
        return (str_starts_with($this->relative, 'server/app/') || str_starts_with($this->relative, 'server/plugins/'))
            && ! str_starts_with($this->relative, self::DRIVER_ALLOWED);
    }

    /**
     * A helper function outside wiring, and a read of the environment outside its places.
     *
     * @param  Node\Expr\FuncCall  $call  The call.
     */
    private function checkFunctionCall(Node\Expr\FuncCall $call): void
    {
        if (! $call->name instanceof Node\Name) {
            return;
        }
        $name = strtolower($call->name->getLast());
        if ($call->name->isFullyQualified() && $call->name->toString() !== $call->name->getLast()) {
            return;
        }
        if ($name === 'env' && $this->type !== PathType::Configuration) {
            $this->report('environment', 'env() is read in config/ only');
        } elseif (in_array($name, self::ENVIRONMENT_FUNCTIONS, true) && ! $this->mayReadTheProcessEnvironment()) {
            $this->report('environment', $name.'() is read in config/ only');
        } elseif (in_array($name, ['encrypt', 'decrypt'], true)) {
            $this->report('encryptedCast', $name.'() is not used; stored data uses the keyring');
        } elseif (in_array($name, self::HELPERS, true) && ! $this->type->allowsFacades()) {
            $this->report('helper', $name.'() is used in wiring only; take the service by constructor');
        }
    }

    /**
     * Whether this file may read the process environment directly.
     */
    private function mayReadTheProcessEnvironment(): bool
    {
        return $this->type === PathType::Configuration || $this->type === PathType::EntryPoint || $this->isInTests();
    }

    /**
     * Whether this file is under either app's `tests/` or a plugin's `Tests/`.
     */
    private function isInTests(): bool
    {
        return str_starts_with($this->relative, 'server/tests/') || str_starts_with($this->relative, 'referenceFrontend/tests/')
            || (str_starts_with($this->relative, 'server/plugins/') && str_contains($this->relative, '/Tests/'));
    }

    /**
     * Whether a parent class declares an untyped property of that name, which a child cannot type.
     *
     * @param  string  $parent  The parent class.
     * @param  string  $property  The property's name.
     */
    private function parentHasUntypedProperty(string $parent, string $property): bool
    {
        if (! $this->asked->exists($parent)) {
            return false;
        }
        $reflection = new \ReflectionClass($parent);

        return $reflection->hasProperty($property) && ! $reflection->getProperty($property)->hasType();
    }

    /**
     * A name as resolved against the file's namespace and imports.
     *
     * @param  Node\Name  $name  The name.
     */
    private function resolvedName(Node\Name $name): string
    {
        $resolved = $name->getAttribute('resolvedName');

        return ltrim($resolved instanceof Node\Name ? $resolved->toString() : $name->toString(), '\\');
    }

    /**
     * Keep one finding.
     *
     * @param  string  $rule  The rule's code.
     * @param  string  $detail  What was found.
     * @param  ?string  $where  The function it is in, when not the walk's current scope.
     */
    private function report(string $rule, string $detail, ?string $where = null): void
    {
        $this->findings[] = new Finding($this->relative, $where ?? (implode('::', $this->scope) ?: '-'), $rule, $detail);
    }
}
