<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\PermissionAnswer;
use App\Contracts\PersonRecordAnswer;
use App\Enums\Catalogue\VisibilityClass;
use App\Http\Middleware\AnswerStatus;
use App\Services\Contract\DeclaredTypes;
use App\Support\Contract\AlwaysPresent;
use App\Support\Contract\MayBeLeftOut;
use App\Support\PublicId;
use App\Support\Refusal;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Symfony\Component\HttpFoundation\Response as BaseResponse;

/**
 * Turns what an operation returned into its answer (docs/design.md API-1, API-3, API-6, SEC-10).
 *
 * An operation returns a resource, null, or a {@see Refusal}. A resource is a `final readonly` class
 * whose public typed properties are the answer's fields, in their order: a string, number, boolean or
 * null as it is, a backed enum as its value, a {@see PublicId} as its text, a moment in UTC ISO 8601, a
 * list item by item, a map (`array<string, T>`) as an object of its values, empty or not, and another
 * resource as an object, empty or not. A null field marked {@see MayBeLeftOut} is left out. A resource
 * that is one person's record
 * ({@see PersonRecordAnswer}) carries a {@see Visibility} on every field, and a field leaves only when
 * the permission function says the caller may see its class for that person; a nested record is judged
 * for its own person. A record is given whole or not at all (R129): one whose field marked
 * {@see AlwaysPresent} the caller may not see, or whose such field holds a record that is not given, is
 * not given. In a list it is left out of the list; as the whole answer it is answered as not found, as a
 * record the caller may not reach is; anywhere else its field is left out, and that field's own record is
 * not given in turn where the field is marked {@see AlwaysPresent}. Null is an answer with no body, 204 unless the operation declares otherwise. A
 * refusal is the one envelope. The status of a success is set afterwards by the route's
 * {@see AnswerStatus}, where one is declared. How many people a resource held is kept on the request
 * ({@see PeopleAnswered}), for the record of a key's export.
 */
final readonly class AnswerWriter
{
    /** How every answer is written as JSON. */
    public const int JSON_FLAGS = JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR;

    /**
     * @param  PermissionAnswer  $permissions  Says which visibility classes the caller may see.
     * @param  DeclaredTypes  $types  Reads a field's doc type, which says whether an array is a map.
     */
    public function __construct(private PermissionAnswer $permissions, private DeclaredTypes $types = new DeclaredTypes) {}

    /**
     * The answer to a request.
     *
     * @param  object|array<mixed>|scalar|null  $result  What the operation returned: a resource, null, a refusal, or a response it made itself; anything else is a mistake.
     * @param  Request  $request  The request, which carries the caller.
     *
     * @throws \LogicException When the operation returned something that is none of those.
     */
    public function write(mixed $result, Request $request): BaseResponse
    {
        if ($result instanceof BaseResponse) {
            return $result;
        }
        if ($result instanceof Refusal) {
            return new RefusalResponse($result);
        }
        if ($result === null) {
            return new Response('', 204);
        }
        if (! is_object($result)) {
            throw new \LogicException('An operation returns a resource, null or a refusal, and this one returned a '.get_debug_type($result).'.');
        }
        PeopleAnswered::count($result, $request);
        $fields = $this->given($result, Caller::of($request));
        if ($fields === null) {
            return new RefusalResponse(StandardRefusals::notFound());
        }

        return new JsonResponse(json_encode((object) $fields, self::JSON_FLAGS), 200, [], 0, true);
    }

    /**
     * A resource's fields, as the caller may see them: none where the resource is not given to the
     * caller at all.
     *
     * @param  object  $resource  The resource.
     * @param  Caller  $caller  Who is calling.
     * @return array<string, mixed>
     *
     * @throws \LogicException When the resource breaks the rules above.
     */
    public function fields(object $resource, Caller $caller): array
    {
        return $this->given($resource, $caller) ?? [];
    }

    /**
     * A resource's fields, as the caller may see them, or null where it is not given to the caller.
     *
     * @param  object  $resource  The resource.
     * @param  Caller  $caller  Who is calling.
     * @return ?array<string, mixed>
     *
     * @throws \LogicException When the resource breaks the rules above.
     */
    private function given(object $resource, Caller $caller): ?array
    {
        $class = new \ReflectionClass($resource);
        $visible = null;
        if ($resource instanceof PersonRecordAnswer) {
            $visible = $this->permissions->visibleClasses($caller, $resource->belongsTo());
        }
        $fields = [];
        foreach ($class->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }
            $declared = $this->visibilityOf($property);
            if (($declared !== null) !== ($visible !== null)) {
                throw new \LogicException($class->getName().'::$'.$property->getName().': every field of a person carries a visibility class, and no other field does; a person record implements PersonRecordAnswer.');
            }
            $required = $property->getAttributes(AlwaysPresent::class) !== [];
            if ($declared !== null && ! in_array($declared, $visible ?? [], true)) {
                if ($required) {
                    return null;
                }

                continue;
            }
            $value = $property->getValue($resource);
            if ($value === null && $property->getAttributes(MayBeLeftOut::class) !== []) {
                continue;
            }
            $written = is_array($value) && $this->declaresMap($property)
                ? (object) $this->items($value, $caller)
                : $this->value($value, $caller);
            if ($written === NotGiven::Record) {
                if ($required) {
                    return null;
                }

                continue;
            }
            $fields[$property->getName()] = $written;
        }

        return $fields;
    }

    /**
     * The items of a list or a map as the answer writes them, without those that are not given.
     *
     * @param  array<mixed>  $items  The items.
     * @param  Caller  $caller  Who is calling, for a record among them.
     * @return array<mixed> A list stays a list.
     */
    private function items(array $items, Caller $caller): array
    {
        $written = [];
        foreach ($items as $key => $item) {
            $value = $this->value($item, $caller);
            if ($value !== NotGiven::Record) {
                $written[$key] = $value;
            }
        }

        return array_is_list($items) ? array_values($written) : $written;
    }

    /**
     * One field's value, as the answer writes it.
     *
     * @param  array<mixed>|scalar|object|resource|null  $value  The property's value.
     * @param  Caller  $caller  Who is calling, for a nested person record.
     * @return mixed The value, or {@see NotGiven::Record} for a record that is not given to the caller.
     *
     * @throws \LogicException For a value an answer cannot carry.
     */
    private function value(mixed $value, Caller $caller): mixed
    {
        return match (true) {
            $value === null, is_scalar($value) => $value,
            $value instanceof \BackedEnum => $value->value,
            $value instanceof PublicId => $value->value,
            $value instanceof \DateTimeInterface => \DateTimeImmutable::createFromInterface($value)->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z'),
            is_array($value) && array_is_list($value) => $this->items($value, $caller),
            is_array($value) => (object) $this->items($value, $caller),
            $value instanceof \UnitEnum => throw new \LogicException('An answer carries a backed enum, never a pure one.'),
            is_object($value) => ($given = $this->given($value, $caller)) === null ? NotGiven::Record : (object) $given,
            default => throw new \LogicException('An answer cannot carry a '.get_debug_type($value).'.'),
        };
    }

    /**
     * Whether a property's doc type declares it a map, `array<string, T>`, which is an object even when
     * it is empty; a nested array that is not a list is written as an object whatever it declares.
     *
     * @param  \ReflectionProperty  $property  The property.
     */
    private function declaresMap(\ReflectionProperty $property): bool
    {
        $doc = $this->types->property($property);
        $constructor = $property->getDeclaringClass()->getConstructor();
        if ($doc === null && $constructor !== null && $property->isPromoted()) {
            $doc = $this->types->parameter($constructor, $property->getName());
        }
        if ($doc === null) {
            return false;
        }
        try {
            $union = $this->types->parse($doc['type'], $property->getDeclaringClass());
        } catch (\InvalidArgumentException) {
            return false;
        }
        foreach ($union as $type) {
            if ($type->name === 'array' && count($type->arguments) === 2) {
                return true;
            }
        }

        return false;
    }

    /**
     * The visibility class a property declares, if any.
     *
     * @param  \ReflectionProperty  $property  The property.
     */
    private function visibilityOf(\ReflectionProperty $property): ?VisibilityClass
    {
        $attributes = $property->getAttributes(Visibility::class);

        return $attributes === [] ? null : $attributes[0]->newInstance()->class;
    }
}
