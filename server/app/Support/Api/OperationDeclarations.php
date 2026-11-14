<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\Permissions\RecordOfPerson;
use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\FreshProof;
use App\Enums\Catalogue\Permission;
use App\Enums\Catalogue\RateLimitClass;
use App\Enums\Catalogue\RefusalCode;
use App\Enums\Catalogue\Relationship;
use App\Enums\Catalogue\TokenScope;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Middleware\AnswerStatus;
use App\Http\Middleware\CheckFreshProof;
use App\Http\Middleware\CheckPermission;
use App\Http\Middleware\CheckScope;
use App\Http\Middleware\DeclareRefusals;
use App\Http\Middleware\KeepIdempotency;
use App\Http\Middleware\RateLimit;
use App\Models\People\Person;
use App\Support\Contract\FieldPresence;
use Illuminate\Routing\Route;

/**
 * Reads what an operation declares from its route (docs/design.md API-1, API-10).
 *
 * An operation is a route in the `api` group whose action is a single-action controller. It declares
 * itself with route middleware, and the middleware that declares is the middleware that enforces: four
 * that every operation carries ({@see CheckPermission}, {@see RateLimit}, {@see CheckFreshProof},
 * {@see CheckScope}) and three it carries when they apply ({@see KeepIdempotency},
 * {@see DeclareRefusals}, {@see AnswerStatus}), and the permission's mark that the operation acts only on
 * the caller's own records ({@see CheckPermission::ownRecords()}). This class is the one reader of those
 * declarations: the steps of the layer, the route walk and the contract generator all read a route
 * through it.
 *
 * Whether an operation is about the person its path names (R129, SEC-10) is read once here, for the step
 * for records and the contract alike. An operation whose answer is one person's record
 * ({@see PersonRecordAnswer}) that is not given to every caller, and whose path names a person or a record
 * of one person ({@see RecordOfPerson}), as its controller's parameters say, is about that person, and a caller must see what {@see FieldPresence::classesToGive()} says of them to
 * be answered at all: that is read
 * from the return type of its controller, and never marked. An operation whose answer is not one
 * person's record, a list of a person's records or an answer with no body, says so with
 * {@see CheckPermission::namingPerson()}, and a caller must see the name of the person its path names.
 */
final readonly class OperationDeclarations
{
    /** The route group every operation is in. */
    public const string GROUP = 'api';

    /** The path parameter that names a person. */
    public const string PERSON_PARAMETER = 'personId';

    /** The namespace an operation's controller is in, under a folder for its tag. */
    public const string CONTROLLER_NAMESPACE = 'App\\Http\\Controllers\\Api\\';

    /**
     * Whether a route is an operation of the API.
     *
     * @param  Route  $route  The route.
     */
    public function isOperation(Route $route): bool
    {
        return in_array(self::GROUP, $this->middlewareOf($route), true);
    }

    /**
     * The operation's id: its controller's name in lowerCamelCase.
     *
     * @param  Route  $route  An operation's route.
     * @return ?string Null when the route has no controller class.
     */
    public function operationId(Route $route): ?string
    {
        $controller = $route->getControllerClass();
        if ($controller === null) {
            return null;
        }
        $position = strrpos($controller, '\\');

        return lcfirst($position === false ? $controller : substr($controller, $position + 1));
    }

    /**
     * What an operation declares.
     *
     * @param  Route  $route  An operation's route.
     *
     * @throws \LogicException When the declarations are not whole; the route walk reports each problem.
     */
    public function read(Route $route): OperationDeclaration
    {
        $found = $this->parse($route);
        $problems = $found['problems'];
        if ($problems !== [] || $found['rateLimitClass'] === null || $found['freshProof'] === null || $found['scopes'] === null || ! $found['permissionDeclared']) {
            throw new \LogicException('The operation at '.$route->uri().' does not declare itself whole: '.implode('; ', $problems ?: ['a declaration is missing']));
        }

        return new OperationDeclaration(
            $this->operationId($route) ?? '',
            (string) $route->getControllerClass(),
            $route->methods()[0],
            $route->uri(),
            $found['permission'],
            $found['rateLimitClass'],
            $found['freshProof'],
            $found['scopes'],
            $found['takesIdempotencyKey'],
            $found['refusals'],
            $found['answerStatus'],
            $found['ownRecordsOnly'],
            $found['namesPathPerson'] || $found['pathPersonClasses'] !== [],
            $found['pathPersonClasses'],
        );
    }

    /**
     * Everything wrong with an operation's declarations, its controller's name included: the route walk's
     * findings. None means the operation declares itself whole.
     *
     * @param  Route  $route  An operation's route.
     * @return list<string>
     */
    public function problems(Route $route): array
    {
        $found = $this->parse($route);
        $problems = $found['problems'];
        foreach (['permission' => $found['permissionDeclared'], 'rate limit class' => $found['rateLimitClass'] !== null,
            'fresh proof' => $found['freshProof'] !== null, 'scopes' => $found['scopes'] !== null] as $what => $declared) {
            if (! $declared) {
                $problems[] = "declares no {$what}";
            }
        }

        return [...$problems, ...$this->controllerProblems($route)];
    }

    /**
     * Read the declarations from the route's middleware, keeping every problem met.
     *
     * @param  Route  $route  The route.
     * @return array{problems: list<string>, permissionDeclared: bool, permission: ?Permission, ownRecordsOnly: bool, namesPathPerson: bool, pathPersonClasses: list<VisibilityClass>, rateLimitClass: ?RateLimitClass, freshProof: ?FreshProof, scopes: ?list<TokenScope>, takesIdempotencyKey: bool, refusals: list<RefusalCode>, answerStatus: ?int}
     */
    private function parse(Route $route): array
    {
        $found = ['problems' => [], 'permissionDeclared' => false, 'permission' => null, 'ownRecordsOnly' => false, 'namesPathPerson' => false, 'pathPersonClasses' => [], 'rateLimitClass' => null, 'freshProof' => null,
            'scopes' => null, 'takesIdempotencyKey' => false, 'refusals' => [], 'answerStatus' => null];
        $seen = [];
        foreach ($this->middlewareOf($route) as $middleware) {
            [$name, $parameters] = array_pad(explode(':', $middleware, 2), 2, '');
            $values = $parameters === '' ? [] : explode(',', $parameters);
            if (! in_array($name, [CheckPermission::class, RateLimit::class, CheckFreshProof::class, CheckScope::class,
                KeepIdempotency::class, DeclareRefusals::class, AnswerStatus::class], true)) {
                continue;
            }
            if (isset($seen[$name])) {
                $found['problems'][] = 'declares '.class_basename($name).' twice';

                continue;
            }
            $seen[$name] = true;
            match ($name) {
                CheckPermission::class => [$found['permissionDeclared'], $found['permission'], $found['ownRecordsOnly'], $found['namesPathPerson']] = $this->readPermission($values, $found['problems']),
                RateLimit::class => $found['rateLimitClass'] = $this->one(RateLimitClass::class, $values, 'rate limit class', $found['problems']),
                CheckFreshProof::class => $found['freshProof'] = $this->one(FreshProof::class, $values, 'fresh proof', $found['problems']),
                CheckScope::class => $found['scopes'] = $this->many(TokenScope::class, $values, 'scope', $found['problems']),
                KeepIdempotency::class => $found['takesIdempotencyKey'] = $this->none($values, $found['problems']),
                DeclareRefusals::class => $found['refusals'] = $this->many(RefusalCode::class, $values, 'refusal code', $found['problems']),
                AnswerStatus::class => $found['answerStatus'] = $this->status($values, $found['problems']),
            };
        }
        // Laravel drops at run time whatever withoutMiddleware() names, so a step listed above may not run.
        foreach ($route->excludedMiddleware() as $excluded) {
            $found['problems'][] = 'takes the step '.(is_string($excluded) ? $excluded : get_debug_type($excluded)).' off its route, where no operation leaves out a step of the layer';
        }
        $answered = $route->parameterNames() === [] ? [] : $this->personRecordsAnswered($route);
        if ($found['namesPathPerson'] && ! in_array(self::PERSON_PARAMETER, $route->parameterNames(), true)) {
            $found['problems'][] = 'declares that it names the person its path names, and its path names no '.self::PERSON_PARAMETER;
        }
        $derived = [];
        foreach ($answered as $class) {
            foreach (FieldPresence::classesToGive($class) as $needed) {
                $derived[$needed->value] = $needed;
            }
        }
        if ($found['namesPathPerson'] && $derived !== []) {
            $found['problems'][] = 'declares that it names the person its path names, which its answer, one person\'s record, says already';
        }
        $found['pathPersonClasses'] = $found['namesPathPerson'] ? [VisibilityClass::Name] : array_values($derived);
        if ($found['permissionDeclared'] && $found['scopes'] !== null && ($found['permission'] === null) !== ($found['scopes'] === [])) {
            $found['problems'][] = 'a public operation lists no scope, and every other lists at least one';
        }

        return $found;
    }

    /**
     * The classes of one person's record that the operation's controller answers with, beside a refusal,
     * read from the return type of `__invoke`, where the controller is given a person or a record of one
     * person ({@see RecordOfPerson}) for a parameter of its path; none for any other.
     *
     * @param  Route  $route  The route.
     * @return list<class-string<PersonRecordAnswer>>
     */
    private function personRecordsAnswered(Route $route): array
    {
        $controller = $route->getControllerClass();
        if ($controller === null || ! method_exists($controller, '__invoke')) {
            return [];
        }
        $invoke = new \ReflectionMethod($controller, '__invoke');
        $aboutPerson = false;
        foreach ($invoke->getParameters() as $parameter) {
            $type = $parameter->getType();
            $aboutPerson = $aboutPerson || (in_array($parameter->getName(), $route->parameterNames(), true) && $type instanceof \ReflectionNamedType
                && (is_a($type->getName(), Person::class, true) || is_a($type->getName(), RecordOfPerson::class, true)));
        }
        if (! $aboutPerson) {
            return [];
        }
        $type = $invoke->getReturnType();
        $records = [];
        foreach ($type instanceof \ReflectionUnionType ? $type->getTypes() : [$type] as $one) {
            if ($one instanceof \ReflectionNamedType && ! $one->isBuiltin() && is_a($one->getName(), PersonRecordAnswer::class, true)) {
                $records[] = $one->getName();
            }
        }

        return $records;
    }

    /**
     * The permission declaration: one key, or `public`, and for an operation on the caller's own records
     * alone, or on the records given to the caller's roles alone, `ownRecords` after the key, or for one
     * about the person its path names, `namesPerson`.
     *
     * @param  list<string>  $values  The middleware's parameters.
     * @param  list<string>  $problems  The problems met so far.
     * @return array{0: bool, 1: ?Permission, 2: bool, 3: bool} Whether it is declared, the permission (null
     *                                                          for public), whether it is for own records
     *                                                          alone, and whether it names its path's person.
     *
     * @param-out list<string> $problems
     */
    private function readPermission(array $values, array &$problems): array
    {
        if ($values === [CheckPermission::PUBLIC]) {
            return [true, null, false, false];
        }
        $ownRecords = count($values) === 2 && $values[1] === CheckPermission::OWN_RECORDS;
        $namesPerson = count($values) === 2 && $values[1] === CheckPermission::NAMES_PERSON;
        $permission = $this->one(Permission::class, $ownRecords || $namesPerson ? [$values[0]] : $values, 'permission', $problems);
        if ($ownRecords && $permission !== null && array_intersect([Relationship::Own->value, Relationship::QueueRole->value], array_map(static fn (Relationship $relationship): string => $relationship->value, $permission->relationships())) === []) {
            $problems[] = "declares {$permission->value} for own records alone, which the relationship own does not give";
        }

        return [$permission !== null, $permission, $ownRecords, $namesPerson];
    }

    /**
     * Exactly one value of a catalogue.
     *
     * @template TCase of \BackedEnum
     *
     * @param  class-string<TCase>  $catalogue  The enum.
     * @param  list<string>  $values  The middleware's parameters.
     * @param  string  $what  What the value is, for a problem.
     * @param  list<string>  $problems  The problems met so far.
     * @return ?TCase
     *
     * @param-out list<string> $problems
     */
    private function one(string $catalogue, array $values, string $what, array &$problems): ?\BackedEnum
    {
        if (count($values) !== 1) {
            $problems[] = "declares {$what} with ".count($values).' values, where it takes one';

            return null;
        }

        return $this->many($catalogue, $values, $what, $problems)[0] ?? null;
    }

    /**
     * Values of a catalogue, each once.
     *
     * @template TCase of \BackedEnum
     *
     * @param  class-string<TCase>  $catalogue  The enum.
     * @param  list<string>  $values  The middleware's parameters.
     * @param  string  $what  What a value is, for a problem.
     * @param  list<string>  $problems  The problems met so far.
     * @return list<TCase>
     *
     * @param-out list<string> $problems
     */
    private function many(string $catalogue, array $values, string $what, array &$problems): array
    {
        $cases = [];
        foreach ($values as $value) {
            $case = $catalogue::tryFrom($value);
            if ($case === null) {
                $problems[] = "names the {$what} '{$value}', which is not in the catalogue";
            } elseif (in_array($case, $cases, true)) {
                $problems[] = "names the {$what} '{$value}' twice";
            } else {
                $cases[] = $case;
            }
        }

        return $cases;
    }

    /**
     * A declaration that takes no value.
     *
     * @param  list<string>  $values  The middleware's parameters.
     * @param  list<string>  $problems  The problems met so far.
     *
     * @param-out list<string> $problems
     */
    private function none(array $values, array &$problems): bool
    {
        if ($values !== []) {
            $problems[] = 'gives KeepIdempotency a value, where it takes none';
        }

        return true;
    }

    /**
     * The answer's status: a success status other than 200 or 204, which are the defaults.
     *
     * @param  list<string>  $values  The middleware's parameters.
     * @param  list<string>  $problems  The problems met so far.
     *
     * @param-out list<string> $problems
     */
    private function status(array $values, array &$problems): ?int
    {
        if (count($values) !== 1 || ! in_array($values[0], ['201', '202', '204'], true)) {
            $problems[] = 'declares an answer status that is not 201, 202 or 204';

            return null;
        }

        return (int) $values[0];
    }

    /**
     * Where the controller breaks the rule: `App\Http\Controllers\Api\<Tag>\<OperationId>`, a class with
     * `__invoke`.
     *
     * @param  Route  $route  The route.
     * @return list<string>
     */
    private function controllerProblems(Route $route): array
    {
        $controller = $route->getControllerClass();
        if ($controller === null) {
            return ['has no controller class'];
        }
        if (preg_match('/^'.preg_quote(self::CONTROLLER_NAMESPACE, '/').'[A-Z][A-Za-z0-9]*\\\\[A-Z][A-Za-z0-9]*$/', $controller) !== 1) {
            return ["names the controller {$controller}, which is not App\\Http\\Controllers\\Api\\<Tag>\\<OperationId>"];
        }
        // A route written with the class alone (`Controller::class`) names the class as its action method.
        if (! class_exists($controller) || ! method_exists($controller, '__invoke') || ! in_array($route->getActionMethod(), ['__invoke', $controller], true)) {
            return ["names the controller {$controller}, which is not a single-action controller"];
        }

        return [];
    }

    /**
     * The route's own middleware, as strings.
     *
     * @param  Route  $route  The route.
     * @return list<string>
     */
    private function middlewareOf(Route $route): array
    {
        return array_values(array_filter($route->middleware(), 'is_string'));
    }
}
