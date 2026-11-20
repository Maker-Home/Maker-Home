<?php

declare(strict_types=1);

namespace Tests\Support;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\NullsafeMethodCall;
use PhpParser\Node\Expr\PropertyFetch;
use PhpParser\Node\Expr\StaticCall;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Identifier;
use PhpParser\Node\Name;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Foreach_;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\ParserFactory;

/**
 * The walk that holds every form to the version it was drawn from (docs/design.md API-26,
 * App\Support\Admin\RecordTags), read from the code as written, so that the check runs again on every
 * change and on samples of a fault alike:
 *
 * - {@see guarded()} reads the generated client for the methods that take `$ifMatch`, each with the place
 *   of that argument.
 * - {@see calls()} reads the frontend's classes for every call of such a method. The tag it is given is
 *   `RecordTags::sent()` of a request, written in the call or kept in a variable of the same method from
 *   that call alone; or the `etag` of what a write the same method made answered ({@see writes()}), a
 *   record it answered or one of the `items` it answered, so a form that saves twice in a row sends the
 *   second save the tag the first one answered; or a parameter of the method that makes the call, which
 *   makes that method one that takes the tag too, so every call of it is held to the same rule. Anything
 *   else (a tag made up, read from the form by hand, or taken from a read) is a fault. A class that makes
 *   such a call is a caller, but where the call's tag is one a write answered alone: no form carries it.
 * - {@see untaggedForms()} reads the templates for each form, form's own page (<x-modal-page>) and box
 *   that asks first (<x-confirm-action>) whose address is a route whose controller is a caller, and finds
 *   those that carry no tag by the kit: `etag` on the kit part, or <x-record-tag> inside the form.
 */
final class RecordTagWalk
{
    /** The field the generated client names the tag by. */
    private const string IF_MATCH = 'ifMatch';

    /** What a call is given where its tag is one a write answered alone, so that no form of it carries one. */
    private const string ANSWERED = 'answered';

    /**
     * The generated client's methods that take the tag, each with the place of its argument.
     *
     * @param  string  $client  The generated client's source.
     * @return array<string, int>
     */
    public static function guarded(string $client): array
    {
        $guarded = [];
        foreach ((new NodeFinder)->findInstanceOf(self::parse($client), ClassMethod::class) as $method) {
            foreach ($method->params as $at => $param) {
                if ($param->var instanceof Variable && $param->var->name === self::IF_MATCH) {
                    $guarded[$method->name->toString()] = $at;
                }
            }
        }
        ksort($guarded);

        return $guarded;
    }

    /**
     * The generated client's methods that write: each that sends its request with a method other than GET.
     *
     * @param  string  $client  The generated client's source.
     * @return list<string>
     */
    public static function writes(string $client): array
    {
        // Read from the text, as the generated client writes each method, so the whole client is not parsed again.
        $writes = [];
        foreach (preg_split('/\n    public function /', $client) ?: [] as $method) {
            if (preg_match('/^(\w+)\(/', $method, $name) === 1 && preg_match('/->send\(\'(?!GET\')[A-Z]+\'/', $method) === 1) {
                $writes[] = $name[1];
            }
        }
        $writes = array_values(array_unique($writes));
        sort($writes);

        return $writes;
    }

    /**
     * Every call of a method that takes the tag, held to the rule.
     *
     * @param  array<string, string>  $sources  The classes, by their path.
     * @param  array<string, int>  $guarded  The client's methods that take the tag, each with the place of its argument.
     * @param  list<string>  $writes  The client's methods that write, whose answers' tags a later call of the same method may take.
     * @return array{faults: list<string>, callers: list<string>} The calls whose tag is not one sent, each
     *                                                            with its place; and the classes that make such a call.
     */
    public static function calls(array $sources, array $guarded, array $writes = []): array
    {
        // Each method is read once into what the rule needs of its calls, so no parsed source is kept.
        $methods = [];
        foreach ($sources as $path => $source) {
            foreach ((new NodeFinder)->findInstanceOf(self::parse($source), Class_::class) as $class) {
                $className = $class->namespacedName?->toString() ?? '';
                foreach ($class->getMethods() as $method) {
                    $calls = [];
                    foreach (self::callsIn($method) as $call) {
                        if ($call->name instanceof Identifier) {
                            $calls[] = ['name' => $call->name->toString(), 'line' => $call->getStartLine(), 'given' => self::verdicts($call->args, $method, $writes)];
                        }
                    }
                    if ($calls !== []) {
                        $methods[] = ['path' => $path, 'class' => $className, 'name' => $method->name->toString(), 'calls' => $calls];
                    }
                }
            }
        }
        $takers = $guarded;
        do {
            $before = $takers;
            $faults = [];
            $callers = [];
            foreach ($methods as $method) {
                foreach ($method['calls'] as $call) {
                    if (! array_key_exists($call['name'], $takers)) {
                        continue;
                    }
                    $given = $call['given']['named'] ?? $call['given'][$takers[$call['name']]] ?? false;
                    if ($given === self::ANSWERED) {
                        continue;
                    }
                    $callers[$method['class']] = true;
                    if (is_int($given)) {
                        $takers[$method['name']] ??= $given;

                        continue;
                    }
                    if ($given !== true) {
                        $faults[] = $method['path'].':'.$call['line'].': the tag given to '.$call['name'].'() is not RecordTags::sent() of the request.';
                    }
                }
            }
        } while ($takers !== $before);
        $callers = array_keys($callers);
        sort($callers);

        return ['faults' => $faults, 'callers' => $callers];
    }

    /**
     * The forms whose address is a route of a caller and that carry no tag by the kit.
     *
     * @param  array<string, string>  $views  The templates, by their path.
     * @param  array<string, string>  $routes  Every named route's controller, by the route's name.
     * @param  list<string>  $callers  The classes that make a call that takes the tag.
     * @return list<string> Each such form, as its template's path and the route it is sent to.
     */
    public static function untaggedForms(array $views, array $routes, array $callers): array
    {
        $untagged = [];
        foreach ($views as $path => $source) {
            $markup = (string) preg_replace('/\{\{--.*?--\}\}/s', '', $source);
            $prefixes = self::prefixes($markup);
            foreach (['x-modal-page', 'x-confirm-action'] as $part) {
                preg_match_all('/<'.$part.'(?=[\s>\/])(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/', $markup, $tags);
                foreach ($tags[0] as $tag) {
                    foreach (self::guardedRoutes($tag, $prefixes, $routes, $callers) as $route) {
                        if (preg_match('/\s:?etag=/', $tag) !== 1) {
                            $untagged[] = $path.' '.$route;
                        }
                    }
                }
            }
            preg_match_all('/(<form(?=[\s>])(?:[^>"\']|"[^"]*"|\'[^\']*\')*>)(.*?)<\/form>/s', $markup, $forms, PREG_SET_ORDER);
            foreach ($forms as [, $tag, $body]) {
                foreach (self::guardedRoutes($tag, $prefixes, $routes, $callers) as $route) {
                    if (! str_contains($body, '<x-record-tag')) {
                        $untagged[] = $path.' '.$route;
                    }
                }
            }
        }
        $untagged = array_values(array_unique($untagged));
        sort($untagged);

        return $untagged;
    }

    /**
     * The routes of callers an opening tag sends to, each by its name: a route named whole, or by a name's
     * end after a variable that holds its start (`route($routes.'ageLines.set', …)`), read as each start the
     * view can give the variable ({@see prefixes()}), or as any start where the walk cannot read them.
     *
     * @param  string  $tag  The opening tag.
     * @param  array<string, list<string>>  $prefixes  The starts each variable of the view can hold, by its name.
     * @param  array<string, string>  $routes  Every named route's controller, by the route's name.
     * @param  list<string>  $callers  The classes that make a call that takes the tag.
     * @return list<string>
     */
    private static function guardedRoutes(string $tag, array $prefixes, array $routes, array $callers): array
    {
        preg_match_all('/route\(\s*(?:\$(\w+)\s*\.\s*)?\'([\w.]+)\'/', $tag, $named, PREG_SET_ORDER);
        $found = [];
        foreach ($named as [, $variable, $name]) {
            $names = $variable === '' ? [$name] : array_map(static fn (string $start): string => $start.$name, $prefixes[$variable] ?? []);
            foreach ($routes as $route => $controller) {
                $matches = $variable !== '' && ! isset($prefixes[$variable]) ? str_ends_with($route, '.'.$name) : in_array($route, $names, true);
                if ($matches && in_array($controller, $callers, true)) {
                    $found[] = $route;
                }
            }
        }

        return $found;
    }

    /**
     * The starts of a route's name a variable of a view can hold, where the view sets it from a string, or
     * from a static method of a class it uses that takes one value of an enum, called with each.
     *
     * @param  string  $markup  The view.
     * @return array<string, list<string>>
     */
    private static function prefixes(string $markup): array
    {
        preg_match_all('/@use\(\'([\w\\\\]+)\'\)/', $markup, $uses);
        $classes = [];
        foreach ($uses[1] as $used) {
            $classes[substr((string) strrchr('\\'.$used, '\\'), 1)] = $used;
        }
        $prefixes = [];
        preg_match_all('/\$(\w+)\s*=\s*\'([\w.]+)\'\s*;/', $markup, $literals, PREG_SET_ORDER);
        foreach ($literals as [, $variable, $value]) {
            $prefixes[$variable][] = $value;
        }
        preg_match_all('/\$(\w+)\s*=\s*\\\\?([\w\\\\]+)::(\w+)\(/', $markup, $calls, PREG_SET_ORDER);
        foreach ($calls as [, $variable, $class, $method]) {
            $class = $classes[$class] ?? $class;
            if (! method_exists($class, $method)) {
                continue;
            }
            $reflected = new \ReflectionMethod($class, $method);
            $type = $reflected->getNumberOfParameters() === 1 ? $reflected->getParameters()[0]->getType() : null;
            $enum = $type instanceof \ReflectionNamedType ? $type->getName() : '';
            if (! $reflected->isStatic() || ! enum_exists($enum)) {
                continue;
            }
            foreach ($enum::cases() as $case) {
                $value = $reflected->invoke(null, $case);
                if (is_string($value)) {
                    $prefixes[$variable][] = $value;
                }
            }
        }

        return $prefixes;
    }

    /**
     * The calls of methods a method makes, in its own body and in the closures it holds.
     *
     * @param  ClassMethod  $method  The method.
     * @return list<MethodCall|NullsafeMethodCall|StaticCall>
     */
    private static function callsIn(ClassMethod $method): array
    {
        $calls = (new NodeFinder)->find($method->stmts ?? [], static fn (Node $node): bool => $node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof StaticCall);

        return array_values(array_filter($calls, static fn (Node $node): bool => $node instanceof MethodCall || $node instanceof NullsafeMethodCall || $node instanceof StaticCall));
    }

    /**
     * What each argument of a call is, as the rule reads it: true for the tag a form sent, {@see ANSWERED}
     * for one a write answered alone, the place of the calling method's parameter it is, or false for
     * anything else; by place, and under `named` for one given by the name the client gives the tag.
     *
     * @param  array<Node>  $args  The call's arguments.
     * @param  ClassMethod  $method  The method that makes the call.
     * @param  list<string>  $writes  The client's methods that write.
     * @return array<int|string, bool|int|string>
     */
    private static function verdicts(array $args, ClassMethod $method, array $writes): array
    {
        $verdicts = [];
        foreach ($args as $at => $arg) {
            if (! $arg instanceof Arg) {
                continue;
            }
            $verdict = self::parameterAt($method, $arg->value) ?? self::isSent($arg->value, $method, $writes);
            if ($verdict === true && ! self::fromForm($arg->value, $method)) {
                $verdict = self::ANSWERED;
            }
            if ($arg->name === null) {
                $verdicts[$at] = $verdict;
            } elseif (in_array($arg->name->toString(), [self::IF_MATCH, 'etag'], true)) {
                $verdicts['named'] = $verdict;
            }
        }

        return $verdicts;
    }

    /**
     * The place of the method's parameter an expression is, where it is one.
     *
     * @param  ClassMethod  $method  The method.
     * @param  Expr  $given  The expression.
     */
    private static function parameterAt(ClassMethod $method, Expr $given): ?int
    {
        if (! $given instanceof Variable || ! is_string($given->name)) {
            return null;
        }
        foreach ($method->params as $at => $param) {
            if ($param->var instanceof Variable && $param->var->name === $given->name) {
                return $at;
            }
        }

        return null;
    }

    /**
     * Whether an expression is the tag a form sent, or one a write answered: `RecordTags::sent()` of a
     * request, the `etag` of what a write of the method answered ({@see isAnswered()}), or a variable the
     * method sets from those alone.
     *
     * @param  Expr  $given  The expression.
     * @param  ClassMethod  $method  The method it is in.
     * @param  list<string>  $writes  The client's methods that write.
     */
    private static function isSent(Expr $given, ClassMethod $method, array $writes): bool
    {
        if (self::isSentCall($given) || self::isAnswered($given, $method, $writes)) {
            return true;
        }
        if (! $given instanceof Variable || ! is_string($given->name)) {
            return false;
        }
        $name = $given->name;
        $assigned = (new NodeFinder)->find($method->stmts ?? [], static fn (Node $node): bool => $node instanceof Assign && $node->var instanceof Variable && $node->var->name === $name);

        return $assigned !== [] && array_reduce($assigned, static fn (bool $all, Node $assign): bool => $all && $assign instanceof Assign
            && (self::isSentCall($assign->expr) || self::isAnswered($assign->expr, $method, $writes)), true);
    }

    /**
     * Whether an expression is, or may be, the tag a form sent: `RecordTags::sent()` of a request, or a
     * variable the method sets from that call at least once.
     *
     * @param  Expr  $given  The expression.
     * @param  ClassMethod  $method  The method it is in.
     */
    private static function fromForm(Expr $given, ClassMethod $method): bool
    {
        if (self::isSentCall($given)) {
            return true;
        }
        if (! $given instanceof Variable || ! is_string($given->name)) {
            return false;
        }
        $name = $given->name;

        return (new NodeFinder)->findFirst($method->stmts ?? [], static fn (Node $node): bool => $node instanceof Assign && $node->var instanceof Variable
            && $node->var->name === $name && self::isSentCall($node->expr)) !== null;
    }

    /**
     * Whether an expression is the `etag` of what a write answered: `$answer->etag`, where the method sets
     * `$answer` from a call of a write alone, or takes it, one by one, from the `items` of such an answer.
     *
     * @param  Expr  $given  The expression.
     * @param  ClassMethod  $method  The method it is in.
     * @param  list<string>  $writes  The client's methods that write.
     */
    private static function isAnswered(Expr $given, ClassMethod $method, array $writes): bool
    {
        if (! $given instanceof PropertyFetch || ! $given->name instanceof Identifier || $given->name->toString() !== 'etag') {
            return false;
        }
        $record = $given->var;
        if (! $record instanceof Variable || ! is_string($record->name)) {
            return false;
        }
        $name = $record->name;
        if (self::isWriteAnswer($name, $method, $writes)) {
            return true;
        }
        $loops = (new NodeFinder)->find($method->stmts ?? [], static fn (Node $node): bool => $node instanceof Foreach_ && $node->valueVar instanceof Variable && $node->valueVar->name === $name);

        return $loops !== [] && array_reduce($loops, static fn (bool $all, Node $loop): bool => $all && $loop instanceof Foreach_ && $loop->expr instanceof PropertyFetch
            && $loop->expr->name instanceof Identifier && $loop->expr->name->toString() === 'items'
            && $loop->expr->var instanceof Variable && is_string($loop->expr->var->name) && self::isWriteAnswer($loop->expr->var->name, $method, $writes), true);
    }

    /**
     * Whether the method sets a variable from calls of writes of the client alone.
     *
     * @param  string  $name  The variable's name.
     * @param  ClassMethod  $method  The method.
     * @param  list<string>  $writes  The client's methods that write.
     */
    private static function isWriteAnswer(string $name, ClassMethod $method, array $writes): bool
    {
        $assigned = (new NodeFinder)->find($method->stmts ?? [], static fn (Node $node): bool => $node instanceof Assign && $node->var instanceof Variable && $node->var->name === $name);

        return $assigned !== [] && array_reduce($assigned, static fn (bool $all, Node $assign): bool => $all && $assign instanceof Assign
            && ($assign->expr instanceof MethodCall || $assign->expr instanceof NullsafeMethodCall)
            && $assign->expr->name instanceof Identifier && in_array($assign->expr->name->toString(), $writes, true), true);
    }

    /**
     * Whether an expression is the call `RecordTags::sent()` of a request held in a variable.
     *
     * @param  Expr  $given  The expression.
     */
    private static function isSentCall(Expr $given): bool
    {
        return $given instanceof StaticCall && $given->class instanceof Name && $given->class->toString() === 'App\\Support\\Admin\\RecordTags'
            && $given->name instanceof Identifier && $given->name->toString() === 'sent'
            && ($given->args[0] ?? null) instanceof Arg && $given->args[0]->value instanceof Variable;
    }

    /**
     * A source parsed, with every name resolved to the class it names.
     *
     * @param  string  $source  The source.
     * @return array<Node>
     */
    private static function parse(string $source): array
    {
        $nodes = (new ParserFactory)->createForNewestSupportedVersion()->parse($source) ?? [];
        $traverser = new NodeTraverser(new NameResolver);

        return $traverser->traverse($nodes);
    }
}
