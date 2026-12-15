<?php

declare(strict_types=1);

namespace App\Support\Dev;

use App\Support\Api\RecordTag;
use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\ArrayItem;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\BinaryOp\Concat;
use PhpParser\Node\Expr\BinaryOp\Plus;
use PhpParser\Node\Expr\ClassConstFetch;
use PhpParser\Node\Expr\FuncCall;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Scalar\Int_;
use PhpParser\Node\Scalar\InterpolatedString;
use PhpParser\Node\Scalar\String_;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\Node\Stmt\Namespace_;
use PhpParser\Node\Stmt\Return_;
use PhpParser\Node\Stmt\Use_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * What `mh dev tag-test-responses` adds to the tests of both applications, so a scripted answer and a test
 * that reads one carry every record's version tag, `etag` (docs/design.md API-26): it parses each file and
 * writes only what it adds, as text put in at the places the parser found, so every other character stays
 * as it was and an item added to an array written over several lines is a line of its own.
 *
 * In the reference frontend's tests, an array that stands for a record the contract answers gains
 * `'etag' => '"r…"'` where the answer writer writes it ({@see RecordTag}): after `id`, after the key, or
 * first, as the contract places it. The tag is the first 32 hex of the SHA-256 of the path of the file the
 * array is written in and the source text of the item it follows, or of the array's first item, so every
 * run writes the same text. Two rules find them:
 * - a body given to a scripted transport, a call whose arguments are a method, a path, a status and a
 *   body, is walked beside the operation's answer in the contract, and every object the schema gives an
 *   `etag` gains one, whatever names it. The walk follows a body written as a constant, or as what a method
 *   returns, of the test's own class, its parents or a support class of the tests, and an argument such a
 *   method puts in what it returns; an array spread into a record, or added to one, is a part of it and
 *   gains no tag of its own;
 * - any other array that holds an item `'id' => …` gains one after it, as does one of four keys or more
 *   that fit only records the contract tags, in its place, and an array a support method of
 *   answers returns for a record named by a key or by nothing ({@see self::SUPPORT_RECORDS}) gains one in
 *   its place.
 *
 * An array that has an `etag` already is left. An array the contract's walk found to be no record, such as
 * a file, is left, and so is what a test expects (the first argument of an assertion) and what it puts in
 * a session. An array with an `'id'` that is not an answer, as a body a test asserts was sent, is
 * named in {@see self::LEAVES} by its file and the source text of its `'id'` item, and is left.
 *
 * In the server's tests, a list of field names that a test compares with the keys of an answer
 * (`array_keys(…)`) gains `'etag'` where the contract writes it, where every record of the contract the
 * names can be the fields of carries a tag; and in a test of the operations, what is compared with a
 * literal of an object's fields that names no tag (`assertSame(['id' => …], $response->json('…'))`,
 * `assertContains`) is compared through `withoutTags()`, which leaves anything with no tag as it is, where
 * it reads an answer: a response's `json()` or its content, directly or through a variable set from one
 * in the same function. The call is written as the formatter writes a name: `self::withoutTags(` in a
 * class that extends the test case that has it, and otherwise `ApiTestCase::withoutTags(` with its import
 * added in the order of the imports. What is not an answer, a hook's body above all, is compared as it is, so a tag
 * that ever appears in it fails its test. A comparison in another form is mended by hand.
 *
 * The files are parsed one at a time and a tree is kept only while it is in use: a first pass keeps of each
 * file the names of its classes and of their parents, and the walk parses a file again where it reaches it,
 * holding the last {@see self::TREES_KEPT} trees by default, so a run over every test of both applications stays
 * within the command line's memory however many files there are. What the walk has decided of a node, and
 * where it has put a tag, is kept by the node's file, type and place in its file, which a second parse of
 * the file gives again.
 */
final class TestResponseTags
{
    /** The methods a scripted answer is given for, read from the call's first argument. */
    private const array METHODS = ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'];

    /** What a tag a test writes looks like. */
    private const string TAG_PATTERN = '/^"[rl][0-9a-f]{32}"$/';

    /** How many constants and methods a walk follows from one body. */
    private const int DEPTH = 6;

    /** The methods of a test's response that read its answer. */
    private const array RESPONSE_READS = ['json', 'getContent', 'decodeResponseJson'];

    /** How many variables back an answer is followed from what a test compares. */
    private const int RESPONSE_DEPTH = 3;

    /** The server's test case that has `withoutTags()`. */
    private const string API_TEST_CASE = 'Tests\\ApiTestCase';

    /** How many parsed files are kept at once, the one in use and those it most lately reached. */
    private const int TREES_KEPT = 64;

    /**
     * The places that are no answer, which a run leaves: by the file under the repository, the source text
     * of each array's `'id'` item in the frontend's tests, and of each list of field names in the server's.
     *
     * @var array<string, list<string>>
     */
    public const array LEAVES = [
        // The fields of a hook's body, which carries no tag, and of a file, which carries none either.
        'server/tests/Unit/Hooks/HookDeliveryContractTest.php' => ["['id', 'name', 'version', 'happenedAt', 'ids', 'changedFields', 'details']"],
        'server/tests/Unit/Api/RecordTagTest.php' => ["['id', 'type']"],
        // What a refusal names of a certification and a document, which carries no tag.
        'referenceFrontend/tests/Feature/Admin/CertificationScreensTest.php' => ['\'id\' => $refusedCertification', '\'id\' => $refusedDocument'],
        // What a refusal names of a registration linked to the one canceled, which carries no tag.
        'referenceFrontend/tests/Feature/Portal/RegistrationsTest.php' => ['\'id\' => A::id(\'router\')'],
        'referenceFrontend/tests/Feature/Admin/Sessions/RegistrantsScreensTest.php' => ['\'id\' => $linkedId'],
        // A walk-in code as the frontend keeps it in the session and sends it back.
        'referenceFrontend/tests/Feature/PublicSessions/WalkInSecretTest.php' => ['\'id\' => $this->codeId'],
        'referenceFrontend/tests/Feature/PublicSessions/WalkInTest.php' => ['\'id\' => $this->codeId'],
    ];

    /**
     * The support methods of answers whose array is a record named by a key or by nothing of its own, by
     * the class's short name and the method's: each array literal they return gains its tag.
     *
     * @var list<string>
     */
    public const array SUPPORT_RECORDS = [];

    /** The parser. */
    private Parser $parser;

    /** @var array<string, mixed> The contract. */
    private array $contract;

    /** @var array<string, string> Each file's source, by its path under the repository. */
    private array $sources = [];

    /** @var array<string, array{0: array<Node>, 1: list<ClassLike>}> The files parsed most lately, the latest last: each one's statements, its names resolved, and its named classes. */
    private array $trees = [];

    /** @var array<string, array{0: string, 1: ?string}> Each class of the files, by its full name: its file and the full name of the class it extends, if any. */
    private array $classes = [];

    /** @var array<string, array<string, true>> The arrays the contract's walk decided, by their file and their place ({@see self::place()}). */
    private array $decided = [];

    /** @var array<string, array<string, true>> The places given a tag, by their file and their place ({@see self::place()}). */
    private array $tagged = [];

    /** @var array<string, list<array{0: int, 1: string}>> The text to put in, by the file, each at its offset. */
    private array $edits = [];

    /** @var array<string, true> The files given the import of {@see self::API_TEST_CASE}, by the file. */
    private array $imported = [];

    /**
     * @param  array<string, mixed>  $contract  The contract, `api/openapi.json`, decoded.
     * @param  array<string, list<string>>  $leaves  The places with an `'id'` item that are no answer ({@see self::LEAVES}).
     * @param  list<string>  $supportRecords  The support methods whose arrays are records named by a key or by nothing ({@see self::SUPPORT_RECORDS}).
     * @param  int  $treesKept  How many parsed files are kept at once ({@see self::TREES_KEPT}); at least one.
     */
    public function __construct(array $contract, private array $leaves = self::LEAVES, private array $supportRecords = self::SUPPORT_RECORDS, private int $treesKept = self::TREES_KEPT)
    {
        $this->parser = (new ParserFactory)->createForHostVersion();
        $this->contract = $contract;
    }

    /**
     * The files of the reference frontend's tests, with every record a test scripts given its tag.
     *
     * @param  array<string, string>  $files  Each file's source, by its path under the repository.
     * @return array<string, array{0: string, 1: int}> Each file that changes: its source as it should be, and how many records gained a tag.
     */
    public function frontend(array $files): array
    {
        $this->read($files);
        $finder = new NodeFinder;
        foreach (array_keys($this->sources) as $file) {
            $statements = $this->tree($file);
            foreach ($finder->find($statements, static fn (Node $node): bool => $node instanceof MethodCall || $node instanceof StaticCall) as $call) {
                /** @var MethodCall|StaticCall $call */
                $this->scripted($call, $file);
                $this->readBack($call, $file);
            }
            foreach ($finder->findInstanceOf($statements, Expr\New_::class) as $new) {
                /** @var Expr\New_ $new */
                $this->constructed($new, $file);
            }
        }
        foreach (array_keys($this->sources) as $file) {
            $statements = $this->tree($file);
            foreach ($finder->findInstanceOf($statements, ClassMethod::class) as $method) {
                /** @var ClassMethod $method */
                $class = $this->classOf($method, $file);
                if ($class === null || ! in_array($class->name?->toString().'::'.$method->name->toString(), $this->supportRecords, true)) {
                    continue;
                }
                foreach ($finder->findInstanceOf($method->stmts ?? [], Return_::class) as $return) {
                    /** @var Return_ $return */
                    if ($return->expr instanceof Array_ && ! isset($this->decided[$file][self::place($return->expr)])) {
                        $this->give($return->expr, $this->item($return->expr, 'key') !== null ? 'key' : null, $file);
                    }
                }
            }
            // What a test expects the frontend sent, kept or drew is no answer, nor what it puts in a session.
            foreach ($finder->find($statements, static fn (Node $node): bool => ($node instanceof MethodCall || $node instanceof StaticCall)
                && $node->name instanceof Identifier && (str_starts_with($node->name->toString(), 'assert') || $node->name->toString() === 'withSession')) as $assertion) {
                /** @var MethodCall|StaticCall $assertion */
                $first = $assertion->args[0] ?? null;
                foreach ($first instanceof Arg ? $finder->findInstanceOf([$first->value], Array_::class) : [] as $expected) {
                    $this->decided[$file][self::place($expected)] = true;
                }
            }
            foreach ($finder->findInstanceOf($statements, Array_::class) as $array) {
                /** @var Array_ $array */
                $id = $this->item($array, 'id');
                if ($id !== null && ! isset($this->decided[$file][self::place($array)]) && ! in_array($this->text($id, $file), $this->leaves[$file] ?? [], true) && ! $this->noRecord($array, $file)) {
                    $this->give($array, 'id', $file);
                } elseif ($id === null && ! isset($this->decided[$file][self::place($array)]) && ($place = $this->fitsOnlyTagged($array)) !== false) {
                    $this->give($array, $place, $file);
                }
            }
        }

        return $this->written();
    }

    /**
     * The files of the server's tests, with each list of an answer's field names given `etag` and each
     * whole answer compared without its tags.
     *
     * @param  array<string, string>  $files  Each file's source, by its path under the repository.
     * @return array<string, array{0: string, 1: int}> Each file that changes: its source as it should be, and how many places changed.
     */
    public function server(array $files): array
    {
        $this->read($files);
        foreach (array_keys($this->sources) as $file) {
            foreach ((new NodeFinder)->find($this->tree($file), static fn (Node $node): bool => $node instanceof MethodCall || $node instanceof StaticCall) as $call) {
                /** @var MethodCall|StaticCall $call */
                if (! $call->name instanceof Identifier || ! in_array($call->name->toString(), ['assertSame', 'assertEquals', 'assertEqualsCanonicalizing', 'assertContains'], true) || count($call->args) < 2) {
                    continue;
                }
                $expected = $call->args[0] instanceof Arg ? $call->args[0]->value : null;
                $actual = $call->args[1] instanceof Arg ? $call->args[1]->value : null;
                if ($expected instanceof ClassConstFetch && $actual !== null && self::calls($actual, 'array_keys')) {
                    // A list of names kept as a constant of the test's class is given the tag where it is written.
                    foreach ($this->followed($expected, $file, []) as [$written, $writtenFile]) {
                        if ($written instanceof Array_) {
                            $this->nameTag($written, $writtenFile);
                        }
                    }

                    continue;
                }
                if (! $expected instanceof Array_ || $actual === null) {
                    continue;
                }
                if (self::calls($actual, 'array_keys')) {
                    // One list of names, or a list of them, one for each record.
                    $lists = $expected->items !== [] && $expected->items[0]->value instanceof Array_ ? array_map(static fn (ArrayItem $item): Expr => $item->value, $expected->items) : [$expected];
                    foreach ($lists as $names) {
                        if ($names instanceof Array_) {
                            $this->nameTag($names, $file);
                        }
                    }
                } elseif (str_contains($file, '/tests/Feature/') && ! self::calls($actual, 'withoutTags') && $this->namesFields($expected) && $this->readsResponse($actual, $file, 0)) {
                    $this->edits[$file][] = [$actual->getStartFilePos(), $this->withoutTagsClass($actual, $file).'::withoutTags('];
                    $this->edits[$file][] = [$actual->getEndFilePos() + 1, ')'];
                    $this->tagged[$file][self::place($actual)] = true;
                }
            }
        }

        return $this->written();
    }

    /**
     * How a call to `withoutTags()` names the class that has it, as the formatter writes a name: `self`
     * where the call is written in a class that extends {@see self::API_TEST_CASE}, and otherwise its short
     * name, its import added to the file once, in the order of the imports. The full name is written only
     * where another import already takes the short name, or where the file has no namespace.
     *
     * @param  Node  $node  What the call is put around.
     * @param  string  $file  The file it is written in.
     */
    private function withoutTagsClass(Node $node, string $file): string
    {
        $class = $this->classOf($node, $file);
        if ($class !== null && ! $this->inAnonymousClass($node, $file) && $this->extendsApiTestCase($class)) {
            return 'self';
        }
        $short = substr(self::API_TEST_CASE, (int) strrpos(self::API_TEST_CASE, '\\') + 1);
        $namespace = (new NodeFinder)->findFirstInstanceOf($this->tree($file), Namespace_::class);
        if (! $namespace instanceof Namespace_ || $namespace->name === null) {
            return '\\'.self::API_TEST_CASE;
        }
        if ($namespace->name->toString() === substr(self::API_TEST_CASE, 0, -strlen($short) - 1)) {
            return $short;
        }
        $uses = [];
        foreach ($namespace->stmts as $statement) {
            if ($statement instanceof Use_ && $statement->type === Use_::TYPE_NORMAL) {
                $uses[] = $statement;
            }
        }
        foreach ($uses as $use) {
            foreach ($use->uses as $item) {
                if ($item->name->toString() === self::API_TEST_CASE) {
                    return $item->getAlias()->toString();
                }
                if (strcasecmp($item->getAlias()->toString(), $short) === 0) {
                    return '\\'.self::API_TEST_CASE;
                }
            }
        }
        if (! isset($this->imported[$file])) {
            $this->imported[$file] = true;
            $line = 'use '.self::API_TEST_CASE.';';
            $key = str_replace('\\', ' ', self::API_TEST_CASE);
            $before = null;
            foreach ($uses as $use) {
                if (count($use->uses) === 1 && strcasecmp(str_replace('\\', ' ', $use->uses[0]->name->toString()), $key) > 0) {
                    $before = $use;

                    break;
                }
            }
            if ($before !== null) {
                $this->edits[$file][] = [$before->getStartFilePos(), $line."\n"];
            } elseif ($uses !== []) {
                $this->edits[$file][] = [$uses[count($uses) - 1]->getEndFilePos() + 1, "\n".$line];
            } elseif ($namespace->stmts !== []) {
                $first = $namespace->stmts[0];
                $comments = $first->getComments();
                $this->edits[$file][] = [$comments === [] ? $first->getStartFilePos() : $comments[0]->getStartFilePos(), $line."\n\n"];
            }
        }

        return $short;
    }

    /**
     * Whether a class extends {@see self::API_TEST_CASE}, through the classes of the files read.
     *
     * @param  ClassLike  $class  The class.
     */
    private function extendsApiTestCase(ClassLike $class): bool
    {
        $seen = [];
        $parent = $class instanceof Class_ ? $class->extends?->toString() : null;
        while ($parent !== null) {
            if ($parent === self::API_TEST_CASE) {
                return true;
            }
            if (isset($seen[$parent])) {
                return false;
            }
            $seen[$parent] = true;
            $parent = $this->classes[$parent][1] ?? null;
        }

        return false;
    }

    /**
     * Whether a node is written inside an anonymous class, where `self` names that class.
     *
     * @param  Node  $node  The node.
     * @param  string  $file  The file it is written in.
     */
    private function inAnonymousClass(Node $node, string $file): bool
    {
        $start = $node->getStartFilePos();

        return (new NodeFinder)->findFirst($this->tree($file), static fn (Node $candidate): bool => $candidate instanceof Class_ && $candidate->isAnonymous()
            && $candidate->getStartFilePos() <= $start && $start <= $candidate->getEndFilePos()) !== null;
    }

    /**
     * Take the files, and index their classes: each file is parsed, its classes' names and their parents'
     * kept, and its tree let go before the next.
     *
     * @param  array<string, string>  $files  Each file's source, by its path.
     */
    private function read(array $files): void
    {
        $this->sources = $files;
        $this->trees = [];
        $this->classes = [];
        $this->decided = [];
        $this->tagged = [];
        $this->edits = [];
        $this->imported = [];
        foreach (array_keys($files) as $file) {
            foreach ((new NodeFinder)->findInstanceOf($this->parsed($file), ClassLike::class) as $class) {
                /** @var ClassLike $class */
                if ($class->namespacedName !== null) {
                    $this->classes[$class->namespacedName->toString()] = [$file, $class instanceof Class_ ? $class->extends?->toString() : null];
                }
            }
        }
    }

    /**
     * A file's statements, its names resolved: kept from a parse of late, or parsed again, the file parsed
     * longest ago let go where more than the number kept would be kept.
     *
     * @param  string  $file  The file, by its path.
     * @return array<Node>
     */
    private function tree(string $file): array
    {
        return $this->kept($file)[0];
    }

    /**
     * The classes of a file that have a name, as {@see self::tree()} keeps them.
     *
     * @param  string  $file  The file, by its path.
     * @return list<ClassLike>
     */
    private function classesIn(string $file): array
    {
        return $this->kept($file)[1];
    }

    /**
     * A file's statements and its named classes, kept from a parse of late or parsed again, and marked as
     * the latest kept.
     *
     * @param  string  $file  The file, by its path.
     * @return array{0: array<Node>, 1: list<ClassLike>}
     */
    private function kept(string $file): array
    {
        if (isset($this->trees[$file])) {
            $kept = $this->trees[$file];
            unset($this->trees[$file]);
        } else {
            $statements = $this->parsed($file);
            $named = [];
            foreach ((new NodeFinder)->findInstanceOf($statements, ClassLike::class) as $class) {
                /** @var ClassLike $class */
                if ($class->namespacedName !== null) {
                    $named[] = $class;
                }
            }
            $kept = [$statements, $named];
            if (count($this->trees) >= max(1, $this->treesKept)) {
                unset($this->trees[array_key_first($this->trees)]);
            }
        }
        $this->trees[$file] = $kept;

        return $kept;
    }

    /**
     * A file's statements as a parse gives them, their names resolved.
     *
     * @param  string  $file  The file, by its path.
     * @return array<Node>
     */
    private function parsed(string $file): array
    {
        return (new NodeTraverser(new NameResolver))->traverse($this->parser->parse($this->sources[$file] ?? '') ?? []);
    }

    /**
     * Where a node stands in its file, which every parse of the file gives it alike: its type and the first
     * and last place of its text.
     *
     * @param  Node  $node  The node.
     */
    private static function place(Node $node): string
    {
        return $node::class.'@'.$node->getStartFilePos().'-'.$node->getEndFilePos();
    }

    /**
     * A class of the files, by its full name, as a parse of its file gives it.
     *
     * @param  string  $name  The class's full name.
     */
    private function classNamed(string $name): ?ClassLike
    {
        $file = $this->classes[$name][0] ?? null;
        if ($file === null) {
            return null;
        }
        foreach ($this->classesIn($file) as $class) {
            if ($class->namespacedName?->toString() === $name) {
                return $class;
            }
        }

        return null;
    }

    /**
     * Each file that changes, with the text found put in, from the end of the file back so each offset
     * still names its place; two pieces at one place keep the order they were found in.
     *
     * @return array<string, array{0: string, 1: int}>
     */
    private function written(): array
    {
        $changed = [];
        foreach ($this->edits as $file => $edits) {
            $at = [];
            foreach ($edits as [$offset, $text]) {
                $at[$offset] = ($at[$offset] ?? '').$text;
            }
            krsort($at);
            $written = $this->sources[$file];
            foreach ($at as $offset => $text) {
                $written = substr($written, 0, $offset).$text.substr($written, $offset);
            }
            $changed[$file] = [$written, count($this->tagged[$file] ?? [])];
        }
        ksort($changed);

        return $changed;
    }

    /**
     * Walk the body of a scripted answer beside its operation's answer in the contract, where the call is
     * one: a method, a path, a status written as a number and a body.
     *
     * @param  MethodCall|StaticCall  $call  The call.
     * @param  string  $file  The file it is written in.
     */
    private function scripted(MethodCall|StaticCall $call, string $file): void
    {
        $args = array_values(array_filter($call->args, static fn (Node $arg): bool => $arg instanceof Arg));
        if (count($args) < 4) {
            return;
        }
        $method = $args[0]->value;
        $status = $args[2]->value;
        if (! $method instanceof String_ || ! in_array($method->value, self::METHODS, true) || ! $status instanceof Int_) {
            return;
        }
        $path = $this->pathOf($args[1]->value, $file);
        $schema = $path === null ? null : $this->getResponseSchema(strtolower($method->value), $path, $status->value);
        if ($schema !== null) {
            $this->walk($args[3]->value, $schema, $file, [], 0);
        }
    }

    /**
     * Walk what a test gives a generated record's `fromArray()` beside that record's schema.
     *
     * @param  MethodCall|StaticCall  $call  The call.
     * @param  string  $file  The file it is written in.
     */
    private function readBack(MethodCall|StaticCall $call, string $file): void
    {
        $schema = $call instanceof StaticCall && $call->name instanceof Identifier && $call->name->toString() === 'fromArray' && $call->class instanceof Name
            ? $this->generatedSchema($call->class->toString())
            : null;
        $arg = $call->args[0] ?? null;
        if ($schema !== null && $arg instanceof Arg) {
            $this->walk($arg->value, $schema, $file, [], 0);
        }
    }

    /**
     * Give a generated record a test builds with `new` its tag, as the argument where its constructor
     * takes it: in its place among arguments given in order, or named.
     *
     * @param  Expr\New_  $new  The construction.
     * @param  string  $file  The file it is written in.
     */
    private function constructed(Expr\New_ $new, string $file): void
    {
        $schema = $new->class instanceof Name ? $this->generatedSchema($new->class->toString()) : null;
        $properties = $schema === null ? [] : (is_array($schema['properties'] ?? null) ? array_map('strval', array_keys($schema['properties'])) : []);
        $index = array_search(RecordTag::FIELD, $properties, true);
        $args = array_values(array_filter($new->args, static fn (Node $arg): bool => $arg instanceof Arg));
        if (! is_int($index) || $args === [] || isset($this->tagged[$file][self::place($new)])) {
            return;
        }
        foreach ($args as $arg) {
            if ($arg->name?->toString() === RecordTag::FIELD || $arg->unpack) {
                return;
            }
        }
        $positional = count(array_filter($args, static fn (Arg $arg): bool => $arg->name === null));
        $there = $index < $positional ? $args[$index]->value : null;
        if ($there instanceof String_ && preg_match(self::TAG_PATTERN, $there->value) === 1) {
            return;
        }
        $follows = $index === 0 ? $args[0] : $args[min($index, count($args)) - 1];
        $tag = "'\"r".substr(hash('sha256', $file."\n".$this->text($follows, $file)), 0, 32)."\"'";
        $this->edits[$file][] = match (true) {
            $index === 0 && $positional > 0 => [$args[0]->getStartFilePos(), $tag.', '],
            $index < $positional => [$args[$index - 1]->getEndFilePos() + 1, ', '.$tag],
            $positional === 0 => [$args[0]->getStartFilePos(), RecordTag::FIELD.': '.$tag.', '],
            default => [$args[count($args) - 1]->getEndFilePos() + 1, ', '.RecordTag::FIELD.': '.$tag],
        };
        $this->tagged[$file][self::place($new)] = true;
    }

    /**
     * The schema of a class of the generated client, by its full name: the contract's schema of its name;
     * none for any other session.
     *
     * @param  string  $class  The class's full name.
     * @return ?array<array-key, mixed>
     */
    private function generatedSchema(string $class): ?array
    {
        if (! str_starts_with($class, 'App\\ApiClient\\')) {
            return null;
        }
        $schema = $this->contract['components']['schemas'][lcfirst(substr($class, strlen('App\\ApiClient\\')))] ?? null;

        return is_array($schema) ? $schema : null;
    }

    /**
     * Where an array with no `'id'` takes its tag, where it stands for a record the contract tags and for
     * nothing else: it has four keys or more, at least one schema holds each of them, and every schema
     * that does carries a tag. The tag follows the field the first such schema writes it after.
     *
     * @param  Array_  $array  The array.
     * @return string|false|null The field it follows, null for first, false where it gains none.
     */
    private function fitsOnlyTagged(Array_ $array): string|false|null
    {
        $keys = array_values(array_diff($this->keys($array), [RecordTag::FIELD]));
        if (count($keys) < 4 || count($keys) !== count($array->items)) {
            return false;
        }
        $place = false;
        foreach (is_array($this->contract['components']['schemas'] ?? null) ? $this->contract['components']['schemas'] : [] as $schema) {
            $properties = is_array($schema) && is_array($schema['properties'] ?? null) ? array_map('strval', array_keys($schema['properties'])) : null;
            if ($properties === null || array_diff($keys, $properties) !== []) {
                continue;
            }
            $index = array_search(RecordTag::FIELD, $properties, true);
            if (! is_int($index)) {
                return false;
            }
            if ($place === false) {
                $place = $index === 0 ? null : $properties[$index - 1];
            }
        }

        return $place;
    }

    /**
     * Whether an array with an `'id'` stands for nothing the contract tags: every schema of the contract
     * with an `id` that holds each of its keys carries no tag, as a file does, and at least one does hold them.
     *
     * @param  Array_  $array  The array.
     * @param  string  $file  The file it is written in, where a constant spread into it is found.
     */
    private function noRecord(Array_ $array, string $file): bool
    {
        $keys = $this->keys($array);
        foreach ($array->items as $item) {
            if ($item->unpack && $item->value instanceof ClassConstFetch) {
                foreach ($this->followed($item->value, $file, []) as [$spread]) {
                    $keys = [...$keys, ...($spread instanceof Array_ ? $this->keys($spread) : [])];
                }
            }
        }
        $keys = array_values(array_diff($keys, [RecordTag::FIELD]));
        $fits = 0;
        foreach (is_array($this->contract['components']['schemas'] ?? null) ? $this->contract['components']['schemas'] : [] as $schema) {
            $properties = is_array($schema) && is_array($schema['properties'] ?? null) ? $schema['properties'] : null;
            if ($properties === null || ! isset($properties['id']) || array_diff($keys, array_map('strval', array_keys($properties))) !== []) {
                continue;
            }
            if (isset($properties[RecordTag::FIELD])) {
                return false;
            }
            $fits++;
        }

        return $fits > 0;
    }

    /**
     * Walk a value beside its schema, giving each record the schema tags its tag.
     *
     * @param  Expr  $value  The value as written.
     * @param  array<array-key, mixed>  $schema  Its schema.
     * @param  string  $file  The file it is written in.
     * @param  array<string, array{0: Expr, 1: string, 2: array<string, mixed>}>  $bound  What each parameter of the method it is written in was given: the argument, its file and what that file's parameters were given.
     * @param  int  $depth  How many constants and methods were followed to reach it.
     * @param  bool  $part  Whether it is a part of a record, spread or added into it, which gains no tag of its own.
     */
    private function walk(Expr $value, array $schema, string $file, array $bound, int $depth, bool $part = false): void
    {
        $schema = $this->resolved($schema, $value);
        if ($schema === []) {
            return;
        }
        if ($value instanceof Variable && is_string($value->name) && isset($bound[$value->name])) {
            [$given, $givenFile, $givenBound] = $bound[$value->name];
            /** @var array<string, array{0: Expr, 1: string, 2: array<string, mixed>}> $givenBound */
            $this->walk($given, $schema, $givenFile, $givenBound, $depth, $part);

            return;
        }
        if ($value instanceof Variable && is_string($value->name)) {
            // A variable of the function it is written in: what it is set to, and what is added to it as a list.
            foreach ($this->assigned($value, $file) as [$assigned, $added]) {
                $inner = $added ? $this->resolved($schema, $assigned) : $schema;
                $itemSchema = $added ? (is_array($inner['items'] ?? null) ? $inner['items'] : null) : $inner;
                if ($itemSchema !== null) {
                    $this->walk($assigned, $itemSchema, $file, $bound, $depth, $part);
                }
            }

            return;
        }
        if ($value instanceof Expr\Ternary) {
            foreach ([$value->if ?? $value->cond, $value->else] as $branch) {
                $this->walk($branch, $schema, $file, $bound, $depth, $part);
            }

            return;
        }
        if ($value instanceof Plus) {
            $this->walk($value->left, $schema, $file, $bound, $depth, true);
            $this->walk($value->right, $schema, $file, $bound, $depth, $part);

            return;
        }
        if ($value instanceof ClassConstFetch || $value instanceof StaticCall || $value instanceof MethodCall) {
            if ($depth < self::DEPTH) {
                foreach ($this->followed($value, $file, $bound) as [$written, $writtenFile, $writtenBound]) {
                    $this->walk($written, $schema, $writtenFile, $writtenBound, $depth + 1, $part);
                }
            }

            return;
        }
        if (! $value instanceof Array_) {
            return;
        }
        $this->decided[$file][self::place($value)] = true;
        $properties = is_array($schema['properties'] ?? null) ? $schema['properties'] : null;
        $items = is_array($schema['items'] ?? null) ? $schema['items'] : null;
        if ($properties === null && $items === null) {
            return;
        }
        if ($properties !== null && isset($properties[RecordTag::FIELD]) && ! $part) {
            $names = array_keys($properties);
            $index = array_search(RecordTag::FIELD, $names, true);
            $this->give($value, is_int($index) && $index > 0 ? (string) $names[$index - 1] : null, $file);
        }
        $others = is_array($schema['additionalProperties'] ?? null) ? $schema['additionalProperties'] : null;
        foreach ($value->items as $item) {
            if ($item->unpack) {
                $this->walk($item->value, $schema, $file, $bound, $depth, true);

                continue;
            }
            $key = $item->key instanceof String_ ? $item->key->value : null;
            $inner = $properties === null
                ? ($item->key === null ? $items : null)
                : ($key !== null && is_array($properties[$key] ?? null) ? $properties[$key] : $others);
            if ($inner !== null) {
                $this->walk($item->value, $inner, $file, $bound, $depth);
            }
        }
    }

    /**
     * A schema with its reference followed, and of several alternatives the one that fits the value best:
     * an object whose fields hold the most of the value's keys, never null.
     *
     * @param  array<array-key, mixed>  $schema  The schema.
     * @param  Expr  $value  The value.
     * @return array<array-key, mixed> Empty where no alternative is a value.
     */
    private function resolved(array $schema, Expr $value): array
    {
        for ($i = 0; $i < 8; $i++) {
            if (isset($schema['$ref']) && is_string($schema['$ref'])) {
                $schema = $this->reference($schema['$ref']);

                continue;
            }
            $alternatives = is_array($schema['oneOf'] ?? null) ? $schema['oneOf'] : null;
            if ($alternatives === null) {
                return $schema;
            }
            $keys = $value instanceof Array_ ? $this->keys($value) : [];
            $best = null;
            $bestScore = PHP_INT_MIN;
            foreach ($alternatives as $alternative) {
                if (! is_array($alternative) || ($alternative['type'] ?? null) === 'null') {
                    continue;
                }
                $resolved = isset($alternative['$ref']) && is_string($alternative['$ref']) ? $this->reference($alternative['$ref']) : $alternative;
                $fields = is_array($resolved['properties'] ?? null) ? array_map('strval', array_keys($resolved['properties'])) : [];
                $score = count(array_intersect($keys, $fields)) - count(array_diff($keys, $fields, [RecordTag::FIELD]));
                if ($score > $bestScore) {
                    [$best, $bestScore] = [$alternative, $score];
                }
            }
            if ($best === null) {
                return [];
            }
            $schema = $best;
        }

        return $schema;
    }

    /**
     * What a constant or a method gives, where the tests write it: a constant's value, or each value a
     * method returns, with what each of the method's parameters was given.
     *
     * @param  ClassConstFetch|StaticCall|MethodCall  $value  The constant or the call.
     * @param  string  $file  The file it is written in.
     * @param  array<string, array{0: Expr, 1: string, 2: array<string, mixed>}>  $bound  What the parameters of the method it is written in were given.
     * @return list<array{0: Expr, 1: string, 2: array<string, array{0: Expr, 1: string, 2: array<string, mixed>}>}>
     */
    private function followed(ClassConstFetch|StaticCall|MethodCall $value, string $file, array $bound): array
    {
        if (! $value->name instanceof Identifier) {
            return [];
        }
        $class = match (true) {
            $value instanceof MethodCall => $value->var instanceof Variable && $value->var->name === 'this' ? $this->classOf($value, $file) : null,
            ! $value->class instanceof Name => null,
            in_array(strtolower($value->class->toString()), ['self', 'static'], true) => $this->classOf($value, $file),
            default => $this->classNamed($value->class->toString()),
        };
        $name = $value->name->toString();
        for ($hops = 0; $class !== null && $hops < 6; $hops++) {
            $classFile = $this->fileOf($class);
            foreach ($class->stmts as $statement) {
                if ($value instanceof ClassConstFetch && $statement instanceof ClassConst) {
                    foreach ($statement->consts as $const) {
                        if ($const->name->toString() === $name) {
                            return [[$const->value, $classFile, []]];
                        }
                    }
                }
                if (! $value instanceof ClassConstFetch && $statement instanceof ClassMethod && $statement->name->toString() === $name) {
                    $given = [];
                    foreach ($statement->params as $position => $parameter) {
                        $arg = $value->args[$position] ?? null;
                        if ($parameter->var instanceof Variable && is_string($parameter->var->name) && $arg instanceof Arg && $arg->name === null && ! $arg->unpack) {
                            $given[$parameter->var->name] = [$arg->value, $file, $bound];
                        }
                    }
                    $returned = [];
                    foreach ((new NodeFinder)->findInstanceOf($statement->stmts ?? [], Return_::class) as $return) {
                        /** @var Return_ $return */
                        if ($return->expr !== null) {
                            $returned[] = [$return->expr, $classFile, $given];
                        }
                    }

                    return $returned;
                }
            }
            $class = $class instanceof Class_ && $class->extends !== null ? $this->classNamed($class->extends->toString()) : null;
        }

        return [];
    }

    /**
     * What a variable is set to in the function it is written in, before it is read: each value, and
     * whether it is added to the variable as an item of a list (`$items[] = …`).
     *
     * @param  Variable  $variable  The variable as it is read.
     * @param  string  $file  The file it is written in.
     * @return list<array{0: Expr, 1: bool}>
     */
    private function assigned(Variable $variable, string $file): array
    {
        $at = $variable->getStartFilePos();
        $function = null;
        foreach ((new NodeFinder)->findInstanceOf($this->tree($file), Node\FunctionLike::class) as $candidate) {
            /** @var Node\FunctionLike&Node $candidate */
            if ($candidate->getStartFilePos() <= $at && $at <= $candidate->getEndFilePos()
                && ($function === null || $candidate->getStartFilePos() >= $function->getStartFilePos())) {
                $function = $candidate;
            }
        }
        if ($function === null) {
            return [];
        }
        $found = [];
        foreach ((new NodeFinder)->findInstanceOf($function->getStmts() ?? [], Expr\Assign::class) as $assign) {
            /** @var Expr\Assign $assign */
            // Only an assignment finished before the read: one that holds the read, as `$x = [...$x, ...]`, means what $x was before it.
            if ($assign->getEndFilePos() >= $at) {
                continue;
            }
            $target = $assign->var;
            if ($target instanceof Variable && $target->name === $variable->name) {
                $found[] = [$assign->expr, false];
            } elseif ($target instanceof Expr\ArrayDimFetch && $target->dim === null && $target->var instanceof Variable && $target->var->name === $variable->name) {
                $found[] = [$assign->expr, true];
            }
        }

        return $found;
    }

    /**
     * Give an array its tag, after the item of the field named, or first where it has no such item.
     *
     * @param  Array_  $array  The array.
     * @param  ?string  $after  The field the tag follows; null for first.
     * @param  string  $file  The file it is written in, which its tag is made from.
     */
    private function give(Array_ $array, ?string $after, string $file): void
    {
        if ($this->item($array, RecordTag::FIELD) !== null || $array->items === [] || isset($this->tagged[$file][self::place($array)])) {
            return;
        }
        $index = 0;
        foreach ($array->items as $position => $item) {
            if ($after !== null && $item->key instanceof String_ && $item->key->value === $after) {
                $index = $position + 1;
            }
        }
        $first = $array->items[0];
        $follows = $array->items[$index === 0 ? 0 : $index - 1];
        $item = "'".RecordTag::FIELD."' => '\"r".substr(hash('sha256', $file."\n".$this->text($follows, $file)), 0, 32)."\"'";
        // An array written over several lines takes the item on a line of its own, indented as its first is.
        $source = $this->sources[$file];
        $lineStart = strrpos(substr($source, 0, $first->getStartFilePos()), "\n");
        $from = $lineStart === false ? 0 : $lineStart + 1;
        $indent = substr($source, $from, $first->getStartFilePos() - $from);
        $ownLine = $first->getStartLine() > $array->getStartLine() && trim($indent) === '';
        $this->edits[$file][] = $index === 0
            ? [$first->getStartFilePos(), $item.($ownLine ? ",\n".$indent : ', ')]
            : [$follows->getEndFilePos() + 1, ($ownLine ? ",\n".$indent : ', ').$item];
        $this->tagged[$file][self::place($array)] = true;
    }

    /**
     * Give a list of an answer's field names `etag` after `id`, where it names `id` and not `etag`.
     *
     * @param  Array_  $names  The list.
     * @param  string  $file  The file it is written in.
     */
    private function nameTag(Array_ $names, string $file): void
    {
        $listed = [];
        foreach ($names->items as $item) {
            if ($item->key !== null || ! $item->value instanceof String_ || $item->value->value === RecordTag::FIELD) {
                return;
            }
            $listed[] = $item->value->value;
        }
        if ($listed === [] || isset($this->tagged[$file][self::place($names)]) || in_array($this->text($names, $file), $this->leaves[$file] ?? [], true)) {
            return;
        }
        // The records of the contract the names can be the fields of: each it requires is named, and each named is its.
        $place = false;
        foreach (is_array($this->contract['components']['schemas'] ?? null) ? $this->contract['components']['schemas'] : [] as $schema) {
            $properties = is_array($schema) && is_array($schema['properties'] ?? null) ? array_map('strval', array_keys($schema['properties'])) : null;
            $required = is_array($schema) && is_array($schema['required'] ?? null) ? array_map('strval', $schema['required']) : [];
            if ($properties === null || array_diff($listed, $properties) !== [] || array_diff($required, $listed, [RecordTag::FIELD]) !== []) {
                continue;
            }
            $index = array_search(RecordTag::FIELD, $properties, true);
            if (! is_int($index)) {
                return;
            }
            $place = $place === false ? ($index === 0 ? null : $properties[$index - 1]) : $place;
        }
        if ($place === false) {
            return;
        }
        $after = $place === null ? false : array_search($place, $listed, true);
        $this->edits[$file][] = is_int($after)
            ? [$names->items[$after]->getEndFilePos() + 1, ", '".RecordTag::FIELD."'"]
            : [$names->items[0]->getStartFilePos(), "'".RecordTag::FIELD."', "];
        $this->tagged[$file][self::place($names)] = true;
    }

    /**
     * The item of an array under a key written as text, if any.
     *
     * @param  Array_  $array  The array.
     * @param  string  $key  The key.
     */
    private function item(Array_ $array, string $key): ?ArrayItem
    {
        foreach ($array->items as $item) {
            if ($item->key instanceof String_ && $item->key->value === $key) {
                return $item;
            }
        }

        return null;
    }

    /**
     * The keys of an array written as text.
     *
     * @param  Array_  $array  The array.
     * @return list<string>
     */
    private function keys(Array_ $array): array
    {
        $keys = [];
        foreach ($array->items as $item) {
            if ($item->key instanceof String_) {
                $keys[] = $item->key->value;
            }
        }

        return $keys;
    }

    /**
     * The source text of a node, as written.
     *
     * @param  Node  $node  The node.
     * @param  string  $file  The file it is written in.
     */
    private function text(Node $node, string $file): string
    {
        $start = $node->getStartFilePos();
        $end = $node->getEndFilePos();

        return $start < 0 || $end < $start ? '' : substr($this->sources[$file], $start, $end - $start + 1);
    }

    /**
     * The class a node is written in.
     *
     * @param  Node  $node  The node.
     * @param  string  $file  The file it is written in.
     */
    private function classOf(Node $node, string $file): ?ClassLike
    {
        $start = $node->getStartFilePos();
        foreach ($this->classesIn($file) as $class) {
            if ($class->namespacedName !== null && ($this->classes[$class->namespacedName->toString()][0] ?? null) === $file
                && $class->getStartFilePos() <= $start && $start <= $class->getEndFilePos()) {
                return $class;
            }
        }

        return null;
    }

    /**
     * The file a class is written in.
     *
     * @param  ClassLike  $class  The class.
     */
    private function fileOf(ClassLike $class): string
    {
        return $this->classes[$class->namespacedName?->toString() ?? ''][0] ?? '';
    }

    /**
     * A path as it is written, each part that is not text read as one segment of an id, its query left off.
     *
     * @param  Expr  $path  The path.
     * @param  string  $file  The file it is written in.
     */
    private function pathOf(Expr $path, string $file): ?string
    {
        $text = match (true) {
            $path instanceof String_ => $path->value,
            $path instanceof Concat => ($this->pathOf($path->left, $file) ?? 'x').($this->pathOf($path->right, $file) ?? 'x'),
            $path instanceof InterpolatedString => implode('', array_map(static fn (Node $part): string => $part instanceof Node\InterpolatedStringPart ? $part->value : 'x', $path->parts)),
            $path instanceof ClassConstFetch, $path instanceof StaticCall, $path instanceof MethodCall => ($followed = $this->followed($path, $file, [])) !== [] ? $this->pathOf($followed[0][0], $followed[0][1]) : null,
            $path instanceof Variable => ($assigned = array_values(array_filter($this->assigned($path, $file), static fn (array $one): bool => ! $one[1]))) !== [] ? $this->pathOf($assigned[count($assigned) - 1][0], $file) : null,
            default => null,
        };

        return $text === null ? null : (string) strtok($text, '?');
    }

    /**
     * The schema of the body an operation answers with at a status, as the contract has it: of the
     * operations whose path matches, the one that names the fewest parameters.
     *
     * @param  string  $method  The method, in lower case.
     * @param  string  $path  The path.
     * @param  int  $status  The status.
     * @return ?array<array-key, mixed>
     */
    private function getResponseSchema(string $method, string $path, int $status): ?array
    {
        $paths = is_array($this->contract['paths'] ?? null) ? $this->contract['paths'] : [];
        $found = null;
        $fewest = PHP_INT_MAX;
        foreach ($paths as $template => $item) {
            if (! is_array($item) || ! is_array($item[$method] ?? null)) {
                continue;
            }
            $pattern = '#^'.preg_replace('/\\\\\{[^}]+\\\\\}/', '[^/]+', preg_quote((string) $template, '#')).'$#';
            $parameters = substr_count((string) $template, '{');
            if (preg_match($pattern, $path) === 1 && $parameters < $fewest) {
                $found = $item[$method];
                $fewest = $parameters;
            }
        }
        $response = is_array($found) && is_array($found['responses'][(string) $status] ?? null) ? $found['responses'][(string) $status] : null;
        if ($response !== null && isset($response['$ref']) && is_string($response['$ref'])) {
            $response = $this->reference($response['$ref']);
        }
        $schema = $response['content']['application/json']['schema'] ?? null;

        return is_array($schema) ? $schema : null;
    }

    /**
     * What a reference inside the contract names.
     *
     * @param  string  $reference  The reference.
     * @return array<array-key, mixed>
     */
    private function reference(string $reference): array
    {
        $node = $this->contract;
        foreach (explode('/', substr($reference, 2)) as $step) {
            $node = is_array($node) ? ($node[$step] ?? null) : null;
        }

        return is_array($node) ? $node : [];
    }

    /**
     * Whether a literal a test expects holds an object's fields anywhere in it, a key written as text, and
     * names no tag: what an answer, or a part of one, would be compared with without its tags.
     *
     * @param  Array_  $expected  The literal.
     */
    private function namesFields(Array_ $expected): bool
    {
        $keys = array_map(static fn (ArrayItem $item): string => $item->key instanceof String_ ? $item->key->value : '', (new NodeFinder)->findInstanceOf([$expected], ArrayItem::class));

        // A literal that names a tag itself expects the tags as they are.
        return array_filter($keys) !== [] && ! in_array(RecordTag::FIELD, $keys, true);
    }

    /**
     * Whether what a test compares reads an answer: it calls a response's method that reads the answer, or
     * reads a variable that the same function set, or walks in a loop, from such a read. A variable given to
     * a method, such as an id a test's own helper looks a hook up by, is not what is compared.
     *
     * @param  Expr  $actual  What the test compares.
     * @param  string  $file  The file it is written in.
     * @param  int  $depth  How many variables back this is from the comparison.
     */
    private function readsResponse(Expr $actual, string $file, int $depth): bool
    {
        foreach (self::RESPONSE_READS as $read) {
            if (self::calls($actual, $read)) {
                return true;
            }
        }
        if ($depth >= self::RESPONSE_DEPTH) {
            return false;
        }
        foreach (self::compared($actual) as $variable) {
            if (! is_string($variable->name) || $variable->name === 'this') {
                continue;
            }
            $values = array_map(static fn (array $assigned): Expr => $assigned[0], $this->assigned($variable, $file));
            foreach ((new NodeFinder)->findInstanceOf($this->tree($file), Foreach_::class) as $loop) {
                /** @var Foreach_ $loop */
                if ($loop->getStartFilePos() < $variable->getStartFilePos() && $variable->getEndFilePos() <= $loop->getEndFilePos()
                    && $loop->valueVar instanceof Variable && $loop->valueVar->name === $variable->name) {
                    $values[] = $loop->expr;
                }
            }
            foreach ($values as $value) {
                if ($this->readsResponse($value, $file, $depth + 1)) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * The variables an expression compares: each it reads, but those given to a method.
     *
     * @param  Node  $node  The expression, or a part of it.
     * @return list<Variable>
     */
    private static function compared(Node $node): array
    {
        if ($node instanceof Variable) {
            return [$node];
        }
        $found = [];
        foreach ($node->getSubNodeNames() as $name) {
            if (($node instanceof MethodCall || $node instanceof StaticCall) && $name === 'args') {
                continue;
            }
            $sub = $node->{$name};
            foreach (is_array($sub) ? $sub : [$sub] as $child) {
                if ($child instanceof Node) {
                    $found = [...$found, ...self::compared($child)];
                }
            }
        }

        return $found;
    }

    /**
     * Whether an expression calls a function or a method of this name anywhere in it.
     *
     * @param  Expr  $expression  The expression.
     * @param  string  $name  The name.
     */
    private static function calls(Expr $expression, string $name): bool
    {
        return (new NodeFinder)->findFirst([$expression], static fn (Node $node): bool => ($node instanceof FuncCall && $node->name instanceof Name && $node->name->toString() === $name)
            || (($node instanceof MethodCall || $node instanceof StaticCall) && $node->name instanceof Identifier && $node->name->toString() === $name)) !== null;
    }
}
