<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Contracts\Authorizer;
use App\Contracts\RateLimits\RefusedPermissions;
use App\Enums\Catalogue\RefusalCode;
use App\Models\People\Person;
use App\Services\People\PersonPathResolver;
use App\Services\Permissions\RecordPermissions;
use App\Services\Sessions\Practice\PracticeAuthorization;
use App\Support\Api\Caller;
use App\Support\Api\FileBodyRequest;
use App\Support\Api\InputIdNames;
use App\Support\Api\InputRecords;
use App\Support\Api\OperationDeclarations;
use App\Support\Api\PathRecords;
use App\Support\Api\PracticeCall;
use App\Support\Api\RefusalResponse;
use App\Support\Api\ResolvedPath;
use App\Support\Contract\AsksBeforeAnotherPerson;
use App\Support\Contract\CatalogueId;
use App\Support\Contract\IdTypedBy;
use App\Support\Contract\JudgedAsPath;
use App\Support\Contract\NotARecord;
use App\Support\Contract\OpaqueBodyRequest;
use App\Support\Contract\PartOf;
use App\Support\Contract\PersonCheckedByOperation;
use App\Support\Refusal;
use Closure;
use Illuminate\Contracts\Container\Container;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * The step that resolves every id the validated input of a call names (docs/design.md API-1, PRM-15, SEC-10):
 * after the input step, the idempotency key and the `If-Match` header are asked for, and before a kept answer, so a
 * repeat with a kept answer is judged again. It walks the input at every depth, arrays and nested objects
 * included, and resolves each key the one table lists ({@see InputIdNames}) by the resolver of its path parameter
 * ({@see PathRecords}), in a fixed order: by the field's full path. A field a request declares in another form (not
 * a record, typed by another field, a part of another record, an entry of a catalogue) is left to the operation's
 * own code.
 *
 * A person the input names is one the call addresses, and is judged here by the one person check, unless the
 * request declares the person checked by the operation's own rule ({@see PersonCheckedByOperation}); a field
 * the request declares judged as a record of its path ({@see JudgedAsPath}) is asked of the operation's own
 * permission. A record judged here that the caller may not reach, and an id of none of such a field, are answered
 * alike, `422 unknownReference` on the field by its full path, and counted. An id of none of a field only looked for
 * is held: the operation runs, finds no record where it takes the field's ({@see InputRecords::one()}) and refuses
 * it there, as it refuses a record of it the caller may not use, so every refusal it gives first answers both alike;
 * an operation that answers success all the same is answered the held refusal and rolled back
 * ({@see RefuseUnknownInputIds}). A GET's
 * query is a list's filter, which only narrows the rows the caller reads, and is never looked for. The records found
 * are kept on the request ({@see InputRecords}), so the operation takes them from there.
 *
 * A call on the practice session (docs/design.md EVT-48) looks for none of its ids: each is a practice id or the
 * caller's own person, any other is answered `unknownReference`, and the call is marked for the step that answers
 * the practice session ({@see PracticeCall}).
 */
final readonly class ResolveInputIds
{
    /** The methods whose input is a filter, never looked for. */
    private const array FILTER_METHODS = ['GET', 'HEAD'];

    /**
     * @param  Container  $container  Holds the form request the input step made.
     * @param  PathRecords  $resolvers  The resolver of each path parameter.
     * @param  RecordPermissions  $records  Judges a record a field declares judged as a record of the path.
     * @param  RefusedPermissions  $refusals  Counts the refusal of such a field as a security event.
     * @param  Authorizer  $permissions  Asks a permission a request declares asked before another person.
     * @param  PracticeAuthorization  $practiceAuthorization  Whether the caller is given the practice session.
     * @param  OperationDeclarations  $operations  The permission the operation asks, which a lapsed second factor refuses on the practice session.
     */
    public function __construct(
        private Container $container,
        private PathRecords $resolvers,
        private RecordPermissions $records,
        private RefusedPermissions $refusals,
        private Authorizer $permissions,
        private PracticeAuthorization $practiceAuthorization,
        private OperationDeclarations $operations,
    ) {}

    /**
     * Resolve the input's ids, refusing at the first judged here that the caller may not be given, and holding the
     * answer to the first id of none of a field only looked for.
     *
     * @param  Request  $request  The request, past the input step.
     * @param  Closure(Request): Response  $next  The rest of the layer.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $route = $request->route();
        $formClass = $route instanceof Route ? self::formRequestOf($route) : null;
        if ($formClass === null || in_array($request->getMethod(), self::FILTER_METHODS, true) || is_subclass_of($formClass, FileBodyRequest::class) || is_subclass_of($formClass, OpaqueBodyRequest::class) || ! $this->container->bound($formClass)) {
            return $next($request);
        }
        $form = $this->container->make($formClass);
        if (! $form instanceof FormRequest) {
            return $next($request);
        }
        $declared = self::declared($formClass);
        $judged = self::judged($formClass);
        $checkedByOperation = self::checkedByOperation($formClass);
        $before = ResolvedPath::find($request)->records ?? [];
        $found = [];
        $held = null;
        $ids = self::ids($form->validated(), '', '');
        ksort($ids);
        $practice = $this->practice($request, $ids, $declared, $before);
        if ($practice instanceof Response) {
            return $practice;
        }
        if ($practice) {
            return $next($request);
        }
        foreach ($ids as $path => [$pattern, $key, $value]) {
            if (self::isDeclared($declared, $pattern)) {
                continue;
            }
            $parameter = InputIdNames::parameterOf($key);
            if ($parameter === null || ! $this->resolvers->has($parameter)) {
                continue;
            }
            $resolver = $this->resolvers->resolverFor($parameter);
            $parent = $resolver->parentParameter();
            if ($parent !== null && ! isset($before[$parent])) {
                continue;
            }
            $first = $resolver instanceof PersonPathResolver ? $this->askedFirst($request, $formClass, $pattern, $value) : null;
            if ($first !== null) {
                return new RefusalResponse($first);
            }
            $record = preg_match(InputIdNames::ID_PATTERN, $value) === 1 ? $resolver->resolve($value, $before) : null;
            // A person an input names is one the call addresses, whom the caller must reach, unless the request
            // declares the operation's own rule decides; a field declared judged as a record of the path is asked as the path is.
            $person = $resolver instanceof PersonPathResolver && ! isset($checkedByOperation[$pattern]);
            $refused = $record === null
                || (isset($judged[$pattern]) && $this->records->refusalForInput($request, $parameter, $record, $judged[$pattern]) !== null)
                || ($person && $record instanceof Person && ! $this->records->isAuthorizedForInputPerson($request, $record));
            if (! $refused) {
                $found[$path] = $record;

                continue;
            }
            if (! isset($judged[$pattern]) && ! $person) {
                // An id of none of a field only found is refused by the operation where it takes the field's
                // record, after every refusal it gives first, as it refuses a record it may not use; a success
                // all the same is answered this ({@see RefuseUnknownInputIds}).
                $held ??= self::unknown($path);

                continue;
            }
            // A field judged here is counted as the path's refusals are, an id of none and a record not reached alike (SEC-28).
            $this->refusals->countPermissionRefusal(Caller::of($request)->logName());

            return new RefusalResponse(self::unknown($path));
        }
        // The form request the operation takes copied the request's attributes when it was made, so it is given them too.
        $kept = new InputRecords($found, $held);
        $kept->keepOn($request);
        $kept->keepOn($form);

        return $next($request);
    }

    /**
     * A call on the practice session (docs/design.md EVT-48): one whose path holds a practice id, or whose input
     * does and whose path names no record but the caller's own person, for a caller given the practice session
     * ({@see PracticeAuthorization}). Its input's ids are not looked for: each must be a practice id or the caller's own
     * person, and any other is answered `unknownReference` on its field, as an id that names nothing, and counted.
     * The call is marked for the step that answers it. False for any other call, whose practice ids are looked for
     * as any id is, and found nowhere.
     *
     * @param  Request  $request  The request.
     * @param  array<string, array{0: string, 1: string, 2: string}>  $ids  The input's ids, by their full path.
     * @param  array<string, true>  $declared  The fields the request declares in another form.
     * @param  array<string, object>  $before  The path's records.
     */
    private function practice(Request $request, array $ids, array $declared, array $before): bool|Response
    {
        $caller = Caller::of($request);
        $own = $caller->signedInPersonId()?->value;
        $listed = array_filter($ids, fn (array $id): bool => ! self::isDeclared($declared, $id[0]) && InputIdNames::parameterOf($id[1]) !== null && $this->resolvers->has((string) InputIdNames::parameterOf($id[1])));
        $field = array_key_first(array_filter($listed, static fn (array $id): bool => PracticeCall::names($id[2])));
        $marked = PracticeCall::find($request) !== null;
        $onlyOwn = array_filter($before, static fn (object $record): bool => ! $record instanceof Person || $record->public_id !== $own) === [];
        if (! $marked && ($field === null || ! $onlyOwn || ! $this->practiceAuthorization->isAuthorized($caller))) {
            return false;
        }
        foreach ($listed as $path => [, , $value]) {
            if (! PracticeCall::names($value) && $value !== $own) {
                $this->refusals->countPermissionRefusal($caller->logName());

                return new RefusalResponse(self::unknown($path));
            }
        }
        if (! $marked) {
            $route = $request->route();
            $lapsed = $this->practiceAuthorization->lapsed($caller, $route instanceof Route ? $this->operations->read($route)->permission : null);
            if ($lapsed !== null) {
                return new RefusalResponse($lapsed);
            }
        }
        (new PracticeCall(null, is_string($field) ? $field : null))->keepOn($request);

        return true;
    }

    /**
     * Every id of an input that a listed key names, at any depth: each value by its full path, with the path's
     * pattern (`*` for an item of a list), its key's last name and the id.
     *
     * @param  array<array-key, mixed>  $input  The input, or a part of it.
     * @param  string  $path  The full path above it, ending in a dot where there is one.
     * @param  string  $pattern  The same with `*` for each item of a list.
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    private static function ids(array $input, string $path, string $pattern): array
    {
        $ids = [];
        foreach ($input as $key => $value) {
            $here = $path.$key;
            $shape = $pattern.(is_int($key) ? '*' : $key);
            if (is_string($key) && is_string($value) && InputIdNames::parameterOf($key) !== null && ! InputIdNames::namesList($key)) {
                $ids[$here] = [$shape, $key, $value];
            } elseif (is_string($key) && is_array($value) && InputIdNames::parameterOf($key) !== null && InputIdNames::namesList($key) && array_is_list($value)) {
                foreach ($value as $index => $item) {
                    if (is_string($item)) {
                        $ids[$here.'.'.$index] = [$shape, $key, $item];
                    }
                }
            } elseif (is_array($value)) {
                $ids = [...$ids, ...self::ids($value, $here.'.', $shape.'.')];
            }
        }

        return $ids;
    }

    /**
     * The fields a request declares in a form the step leaves to the operation's own code, by their full path
     * with `*` for an item of a list.
     *
     * @param  class-string  $formClass  The request's class.
     * @return array<string, true>
     */
    public static function declared(string $formClass): array
    {
        $fields = [];
        foreach ((new \ReflectionClass($formClass))->getAttributes() as $attribute) {
            $made = in_array($attribute->getName(), [NotARecord::class, IdTypedBy::class, PartOf::class, CatalogueId::class], true) ? $attribute->newInstance() : null;
            if ($made instanceof NotARecord || $made instanceof IdTypedBy || $made instanceof PartOf || $made instanceof CatalogueId) {
                $fields[$made->field] = true;
            }
        }

        return $fields;
    }

    /**
     * The refusal of a permission a request declares asked before another person a field names
     * ({@see AsksBeforeAnotherPerson}), where the caller does not hold it for every record and the id is not the
     * caller's own; null otherwise. It reads nothing of the id but whether it is the caller's, so a person and
     * an id of none are refused alike.
     *
     * @param  Request  $request  The request.
     * @param  class-string  $formClass  The request's class.
     * @param  string  $pattern  The field's full path with `*` for an item of a list.
     * @param  string  $value  The id sent.
     */
    private function askedFirst(Request $request, string $formClass, string $pattern, string $value): ?Refusal
    {
        $caller = Caller::of($request);
        foreach ((new \ReflectionClass($formClass))->getAttributes(AsksBeforeAnotherPerson::class) as $attribute) {
            $asked = $attribute->newInstance();
            if ($asked->field !== $pattern || $caller->personId?->value === $value) {
                continue;
            }
            $held = $this->permissions->checkAllRecords($caller, $asked->permission);
            if ($held !== true) {
                return $held;
            }
        }

        return null;
    }

    /**
     * The fields a request declares judged as a record of its path ({@see JudgedAsPath}), by their full path with
     * `*` for an item of a list, each with whether the operation is about the person it names.
     *
     * @param  class-string  $formClass  The request's class.
     * @return array<string, bool>
     */
    public static function judged(string $formClass): array
    {
        $fields = [];
        foreach ((new \ReflectionClass($formClass))->getAttributes(JudgedAsPath::class) as $attribute) {
            $made = $attribute->newInstance();
            $fields[$made->field] = $made->aboutPerson;
        }

        return $fields;
    }

    /**
     * The fields a request declares naming a person the operation checks by its own rule ({@see PersonCheckedByOperation}), by their
     * full path with `*` for an item of a list.
     *
     * @param  class-string  $formClass  The request's class.
     * @return array<string, true>
     */
    public static function checkedByOperation(string $formClass): array
    {
        $fields = [];
        foreach ((new \ReflectionClass($formClass))->getAttributes(PersonCheckedByOperation::class) as $attribute) {
            $fields[$attribute->newInstance()->field] = true;
        }

        return $fields;
    }

    /**
     * Whether a field is declared in another form, by its own path or by the path of an object it is inside: a
     * declared object, such as the path of another operation, holds no id the step looks for.
     *
     * @param  array<string, true>  $declared  The declared fields.
     * @param  string  $pattern  The field's full path with `*` for an item of a list.
     */
    public static function isDeclared(array $declared, string $pattern): bool
    {
        foreach (array_keys($declared) as $field) {
            if ($pattern === $field || str_starts_with($pattern, $field.'.')) {
                return true;
            }
        }

        return false;
    }

    /**
     * The form request an operation's controller takes, by its class; null for one that takes none.
     *
     * @param  Route  $route  The route.
     * @return ?class-string<FormRequest>
     */
    public static function formRequestOf(Route $route): ?string
    {
        $controller = $route->getControllerClass();
        if ($controller === null || ! method_exists($controller, '__invoke')) {
            return null;
        }
        foreach ((new \ReflectionMethod($controller, '__invoke'))->getParameters() as $parameter) {
            $type = $parameter->getType();
            if ($type instanceof \ReflectionNamedType && ! $type->isBuiltin() && is_subclass_of($type->getName(), FormRequest::class)) {
                return $type->getName();
            }
        }

        return null;
    }

    /**
     * The answer to an id that names nothing the caller may be given, the same in every case: the step's own,
     * and an operation's that refuses a record the step found for a reason that must not tell it from none.
     *
     * @param  string  $field  The field's full path.
     */
    public static function unknown(string $field): Refusal
    {
        return new Refusal(RefusalCode::UnknownReference, 'Something this names could not be found.', "{$field} names no record the caller may be given.", [$field => 'Nothing with this id could be found.']);
    }
}
