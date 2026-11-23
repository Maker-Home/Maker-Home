<?php

declare(strict_types=1);

namespace Tests\Support;

use PhpParser\Node;
use PhpParser\Node\Arg;
use PhpParser\Node\Expr;
use PhpParser\Node\Expr\ArrowFunction;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Closure;
use PhpParser\Node\Expr\MethodCall;
use PhpParser\Node\Expr\New_;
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
use PhpParser\PrettyPrinter\Standard;

/**
 * The walk that holds every form to the version it was drawn from (docs/design.md API-26,
 * App\Support\Admin\RecordTags), read from the code as written, so that the check runs again on every
 * change and on samples of a fault alike:
 *
 * - {@see guarded()} reads the generated client for the methods that take `$ifMatch`, each with the place
 *   of that argument.
 * - {@see calls()} reads the frontend's classes for every call of such a method. The tag it is given is
 *   `RecordTags::sent()` of a request, written in the call or kept in a variable of the same method from
 *   that call alone; or the `etag` of what an earlier call of the same method answered, a record it
 *   answered or one of the `items` it answered, so a form that saves twice in a row sends the second save
 *   the tag the first one answered; or the tag a save of several calls carries
 *   (App\Support\Admin\SeveralCallSave, made in the same method from the form's tag alone): the parameter
 *   of the closure given to its `call()`, or its `etag()`; or a parameter of the method that makes the call, which makes that
 *   method one that takes the tag too, so every call of it is held to the same rule. An answered tag is
 *   taken only from a call that takes the tag itself, or from one the contract declares as making a record
 *   ({@see makesRecord()}), and only for the same record ({@see isSameRecord()}). Anything else (a tag made
 *   up, read from the form by hand, or taken from a read, a preview or any other call's answer) is a
 *   fault. A class that makes such a call is a caller, but where the call's tag is one an answer gave
 *   alone: the first call of a chain on a record shown is itself a call that takes the tag, so it makes
 *   its class a caller and is held to the form's tag, and a chain that starts from a record just made
 *   has no form that could carry one.
 * - {@see untaggedForms()} reads the templates for each form, form's own page (<x-modal-page>) and box
 *   that asks first (<x-confirm-action>) whose address is a route whose controller is a caller, and finds
 *   those that carry no tag by the kit: `etag` on the kit part, or <x-record-tag> inside the form or the
 *   kit part, as a form that saves several records draws one for each.
 */
final class RecordTagWalk
{
    /** The field the generated client names the tag by. */
    private const string IF_MATCH = 'ifMatch';

    /** What a call is given where its tag is one an earlier call answered alone, so that no form of it carries one. */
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
     * The operations the contract declares as making a record (`x-ifMatch` of `none: makesRecord`), each by
     * its id, which is the generated client's name for its method.
     *
     * @param  string  $contract  The contract's source.
     * @return list<string>
     */
    public static function makesRecord(string $contract): array
    {
        $decoded = json_decode($contract, true, flags: JSON_THROW_ON_ERROR);
        $makes = [];
        foreach (is_array($decoded) && is_array($decoded['paths'] ?? null) ? $decoded['paths'] : [] as $operations) {
            foreach (is_array($operations) ? $operations : [] as $operation) {
                if (is_array($operation) && is_array($operation['x-ifMatch'] ?? null) && ($operation['x-ifMatch']['none'] ?? null) === 'makesRecord' && is_string($operation['operationId'] ?? null)) {
                    $makes[] = $operation['operationId'];
                }
            }
        }
        $makes = array_values(array_unique($makes));
        sort($makes);

        return $makes;
    }

    /**
     * The operations the contract declares either form of `x-ifMatch` for, each by its id.
     *
     * @param  string  $contract  The contract's source.
     * @return list<string>
     */
    public static function declaringIfMatch(string $contract): array
    {
        $decoded = json_decode($contract, true, flags: JSON_THROW_ON_ERROR);
        $declaring = [];
        foreach (is_array($decoded) && is_array($decoded['paths'] ?? null) ? $decoded['paths'] : [] as $operations) {
            foreach (is_array($operations) ? $operations : [] as $operation) {
                if (is_array($operation) && is_array($operation['x-ifMatch'] ?? null) && is_string($operation['operationId'] ?? null)) {
                    $declaring[] = $operation['operationId'];
                }
            }
        }
        sort($declaring);

        return $declaring;
    }

    /**
     * Every call of a method that takes the tag, held to the rule.
     *
     * @param  array<string, string>  $sources  The classes, by their path.
     * @param  array<string, int>  $guarded  The client's methods that take the tag, each with the place of its argument.
     * @param  list<string>  $makesRecord  The client's methods the contract declares as making a record ({@see makesRecord()}).
     * @return array{faults: list<string>, callers: list<string>} The calls whose tag is not one sent, each
     *                                                            with its place; and the classes that make such a call.
     */
    public static function calls(array $sources, array $guarded, array $makesRecord = []): array
    {
        // The calls whose answer's tag a later call may take: those that take the tag, and those that make a record.
        $answering = ['guarded' => array_keys($guarded), 'makesRecord' => $makesRecord];
        // Each method is read once into what the rule needs of its calls, so no parsed source is kept.
        $methods = [];
        foreach ($sources as $path => $source) {
            foreach ((new NodeFinder)->findInstanceOf(self::parse($source), Class_::class) as $class) {
                $className = $class->namespacedName?->toString() ?? '';
                foreach ($class->getMethods() as $method) {
                    $calls = [];
                    foreach (self::callsIn($method) as $call) {
                        if ($call->name instanceof Identifier) {
                            $calls[] = ['name' => $call->name->toString(), 'line' => $call->getStartLine(), 'given' => self::verdicts($call, $method, $answering)];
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
                preg_match_all('/<'.$part.'(?=[\s>\/])(?:[^>"\']|"[^"]*"|\'[^\']*\')*>/', $markup, $tags, PREG_OFFSET_CAPTURE);
                foreach ($tags[0] as [$tag, $at]) {
                    $close = str_ends_with($tag, '/>') ? false : strpos($markup, '</'.$part.'>', $at);
                    $body = $close === false ? '' : substr($markup, $at + strlen($tag), $close - $at - strlen($tag));
                    foreach (self::guardedRoutes($tag, $prefixes, $routes, $callers) as $route) {
                        if (preg_match('/\s:?etag=/', $tag) !== 1 && ! str_contains($body, '<x-record-tag')) {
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
     * for one an earlier call answered alone, the place of the calling method's parameter it is, or false for
     * anything else; by place, and under `named` for one given by the name the client gives the tag.
     *
     * @param  MethodCall|NullsafeMethodCall|StaticCall  $call  The call.
     * @param  ClassMethod  $method  The method that makes the call.
     * @param  array{guarded: list<string>, makesRecord: list<string>}  $answering  The calls whose answer's tag a later call may take.
     * @return array<int|string, bool|int|string>
     */
    private static function verdicts(MethodCall|NullsafeMethodCall|StaticCall $call, ClassMethod $method, array $answering): array
    {
        // The record a call names is its first argument: every method of the client that takes the tag takes the record's id first.
        $first = $call->args[0] ?? null;
        $record = $first instanceof Arg ? $first->value : null;
        $verdicts = [];
        foreach ($call->args as $at => $arg) {
            if (! $arg instanceof Arg) {
                continue;
            }
            $verdict = self::parameterAt($method, $arg->value) ?? self::isSent($arg->value, $method, $answering, $record);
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
     * Whether an expression is the tag a form sent, or one an earlier call answered for the same record:
     * `RecordTags::sent()` of a request, the `etag` of such an answer ({@see isAnswered()}), or a variable
     * the method sets from those alone.
     *
     * @param  Expr  $given  The expression.
     * @param  ClassMethod  $method  The method it is in.
     * @param  array{guarded: list<string>, makesRecord: list<string>}  $answering  The calls whose answer's tag a later call may take.
     * @param  ?Expr  $record  The record the call it is given to names, as its first argument.
     */
    private static function isSent(Expr $given, ClassMethod $method, array $answering, ?Expr $record): bool
    {
        if (self::isSentCall($given) || self::isAnswered($given, $method, $answering, $record) || self::isSeveralCallTag($given, $method)) {
            return true;
        }
        if (! $given instanceof Variable || ! is_string($given->name)) {
            return false;
        }
        $name = $given->name;
        $assigned = (new NodeFinder)->find($method->stmts ?? [], static fn (Node $node): bool => $node instanceof Assign && $node->var instanceof Variable && $node->var->name === $name);

        return $assigned !== [] && array_reduce($assigned, static fn (bool $all, Node $assign): bool => $all && $assign instanceof Assign
            && (self::isSentCall($assign->expr) || self::isAnswered($assign->expr, $method, $answering, $record)), true);
    }

    /**
     * Whether an expression is, or may be, the tag a form sent: `RecordTags::sent()` of a request, a
     * variable the method sets from that call at least once, or the tag a save of several calls carries
     * ({@see isSeveralCallTag()}), whose first call goes with the form's tag.
     *
     * @param  Expr  $given  The expression.
     * @param  ClassMethod  $method  The method it is in.
     */
    private static function fromForm(Expr $given, ClassMethod $method): bool
    {
        if (self::isSentCall($given) || self::isSeveralCallTag($given, $method)) {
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
     * Whether an expression is the `etag` of what an earlier call answered for the same record:
     * `$answer->etag`, where the method sets `$answer` from calls that take the tag or make a record alone,
     * each on the same record ({@see isSameRecord()}); or takes it, one by one, from the `items` of such an
     * answer, and the call names the item by its own `id`; or `$answer->record->etag`, a record such an answer
     * holds (the purchase a start answers beside its secret), where the call names it by its own `id`,
     * `$answer->record->id`.
     *
     * @param  Expr  $given  The expression.
     * @param  ClassMethod  $method  The method it is in.
     * @param  array{guarded: list<string>, makesRecord: list<string>}  $answering  The calls whose answer's tag a later call may take.
     * @param  ?Expr  $record  The record the call it is given to names, as its first argument.
     */
    private static function isAnswered(Expr $given, ClassMethod $method, array $answering, ?Expr $record): bool
    {
        if (! $given instanceof PropertyFetch || ! $given->name instanceof Identifier || $given->name->toString() !== 'etag') {
            return false;
        }
        $answer = $given->var;
        if ($answer instanceof PropertyFetch && $answer->name instanceof Identifier && $answer->var instanceof Variable && is_string($answer->var->name)) {
            $calls = self::answeringCalls($answer->var->name, $method, $answering);
            $printer = new Standard;

            return $calls !== null && $record instanceof PropertyFetch && $record->name instanceof Identifier && $record->name->toString() === 'id'
                && $printer->prettyPrintExpr($record->var) === $printer->prettyPrintExpr($answer);
        }
        if (! $answer instanceof Variable || ! is_string($answer->name)) {
            return false;
        }
        $name = $answer->name;
        $calls = self::answeringCalls($name, $method, $answering);
        if ($calls !== null) {
            return array_reduce($calls, static fn (bool $all, MethodCall|NullsafeMethodCall $call): bool => $all && self::isSameRecord($call, $name, $answering, $record), true);
        }
        $loops = (new NodeFinder)->find($method->stmts ?? [], static fn (Node $node): bool => $node instanceof Foreach_ && $node->valueVar instanceof Variable && $node->valueVar->name === $name);

        return $loops !== [] && self::isIdOf($record, $name) && array_reduce($loops, static fn (bool $all, Node $loop): bool => $all && $loop instanceof Foreach_ && $loop->expr instanceof PropertyFetch
            && $loop->expr->name instanceof Identifier && $loop->expr->name->toString() === 'items'
            && $loop->expr->var instanceof Variable && is_string($loop->expr->var->name) && self::answeringCalls($loop->expr->var->name, $method, $answering) !== null, true);
    }

    /**
     * The calls a method sets a variable from, where each is a call that takes the tag or makes a record;
     * null where the variable is set from anything else, or not at all.
     *
     * @param  string  $name  The variable's name.
     * @param  ClassMethod  $method  The method.
     * @param  array{guarded: list<string>, makesRecord: list<string>}  $answering  The calls whose answer's tag a later call may take.
     * @return ?list<MethodCall|NullsafeMethodCall>
     */
    private static function answeringCalls(string $name, ClassMethod $method, array $answering): ?array
    {
        $calls = [];
        foreach ((new NodeFinder)->find($method->stmts ?? [], static fn (Node $node): bool => $node instanceof Assign && $node->var instanceof Variable && $node->var->name === $name) as $assign) {
            $call = $assign instanceof Assign ? $assign->expr : null;
            if (! ($call instanceof MethodCall || $call instanceof NullsafeMethodCall) || ! $call->name instanceof Identifier
                || ! in_array($call->name->toString(), [...$answering['guarded'], ...$answering['makesRecord']], true)) {
                return null;
            }
            $calls[] = $call;
        }

        return $calls === [] ? null : $calls;
    }

    /**
     * Whether the record a call names is the one an earlier call answered into a variable: the call names
     * the answer by its own `id`; or the earlier call takes the tag and names the record by the same
     * expression, as its first argument. A call that makes a record answers a record of its own, so it is
     * the same record only by the answer's `id`.
     *
     * @param  MethodCall|NullsafeMethodCall  $earlier  The call whose answer the variable holds.
     * @param  string  $answer  The variable's name.
     * @param  array{guarded: list<string>, makesRecord: list<string>}  $answering  The calls whose answer's tag a later call may take.
     * @param  ?Expr  $record  The record the later call names, as its first argument.
     */
    private static function isSameRecord(MethodCall|NullsafeMethodCall $earlier, string $answer, array $answering, ?Expr $record): bool
    {
        if (self::isIdOf($record, $answer)) {
            return true;
        }
        $first = $earlier->args[0] ?? null;
        if ($record === null || ! $first instanceof Arg || ! $earlier->name instanceof Identifier || ! in_array($earlier->name->toString(), $answering['guarded'], true)) {
            return false;
        }
        $printer = new Standard;

        return $printer->prettyPrintExpr($first->value) === $printer->prettyPrintExpr($record);
    }

    /**
     * Whether an expression is the `id` of a variable: `$answer->id`.
     *
     * @param  ?Expr  $record  The expression.
     * @param  string  $answer  The variable's name.
     */
    private static function isIdOf(?Expr $record, string $answer): bool
    {
        return $record instanceof PropertyFetch && $record->name instanceof Identifier && $record->name->toString() === 'id'
            && $record->var instanceof Variable && $record->var->name === $answer;
    }

    /**
     * Whether an expression is the tag a save of several calls carries (App\Support\Admin\SeveralCallSave):
     * the first parameter of a closure given to `$save->call()`, used inside that closure, or `$save->etag()`, where the method sets
     * `$save` only to such a save made from `RecordTags::sent()` of the request. The save gives its first
     * call the form's tag and each call after it the tag the one before answered.
     *
     * @param  Expr  $given  The expression.
     * @param  ClassMethod  $method  The method it is in.
     */
    private static function isSeveralCallTag(Expr $given, ClassMethod $method): bool
    {
        if ($given instanceof MethodCall && $given->name instanceof Identifier && $given->name->toString() === 'etag' && $given->args === []
            && $given->var instanceof Variable && is_string($given->var->name)) {
            return self::isSeveralCallSave($given->var->name, $method);
        }
        if (! $given instanceof Variable || ! is_string($given->name)) {
            return false;
        }
        $name = $given->name;
        $calls = array_filter((new NodeFinder)->findInstanceOf($method->stmts ?? [], MethodCall::class), static fn (MethodCall $call): bool => $call->name instanceof Identifier
            && $call->name->toString() === 'call' && $call->var instanceof Variable && is_string($call->var->name));
        foreach ($calls as $call) {
            $closure = ($call->args[0] ?? null) instanceof Arg ? $call->args[0]->value : null;
            $parameter = $closure instanceof ArrowFunction || $closure instanceof Closure ? ($closure->params[0] ?? null) : null;
            $body = $closure instanceof ArrowFunction ? [$closure->expr] : ($closure instanceof Closure ? $closure->stmts : []);
            if ($parameter !== null && $parameter->var instanceof Variable && $parameter->var->name === $name
                && (new NodeFinder)->findFirst($body, static fn (Node $node): bool => $node === $given) !== null
                && $call->var instanceof Variable && is_string($call->var->name) && self::isSeveralCallSave($call->var->name, $method)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the method sets a variable only to a save of several calls made from `RecordTags::sent()` of
     * the request, given in the call or kept in a variable set from it alone.
     *
     * @param  string  $name  The variable's name.
     * @param  ClassMethod  $method  The method.
     */
    private static function isSeveralCallSave(string $name, ClassMethod $method): bool
    {
        $assigned = (new NodeFinder)->find($method->stmts ?? [], static fn (Node $node): bool => $node instanceof Assign && $node->var instanceof Variable && $node->var->name === $name);

        return $assigned !== [] && array_reduce($assigned, static function (bool $all, Node $assign) use ($method): bool {
            $made = $assign instanceof Assign ? $assign->expr : null;
            $tag = $made instanceof New_ && $made->class instanceof Name && $made->class->toString() === 'App\\Support\\Admin\\SeveralCallSave'
                && ($made->args[0] ?? null) instanceof Arg ? $made->args[0]->value : null;
            if ($tag === null) {
                return false;
            }
            if (self::isSentCall($tag)) {
                return $all;
            }
            if (! $tag instanceof Variable || ! is_string($tag->name)) {
                return false;
            }
            $tagName = $tag->name;
            $set = (new NodeFinder)->find($method->stmts ?? [], static fn (Node $node): bool => $node instanceof Assign && $node->var instanceof Variable && $node->var->name === $tagName);

            return $all && $set !== [] && array_reduce($set, static fn (bool $each, Node $node): bool => $each && $node instanceof Assign && self::isSentCall($node->expr), true);
        }, true);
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
