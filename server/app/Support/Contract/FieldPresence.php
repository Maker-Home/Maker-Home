<?php

declare(strict_types=1);

namespace App\Support\Contract;

use App\Contracts\PersonRecordResource;
use App\Enums\Catalogue\VisibilityClass;
use App\Support\Api\Visibility;
use App\Support\PublicId;

/**
 * Whether a field of an answer is always in it: the one rule the contract writes as `required` and the
 * answer writer keeps (docs/design.md API-1, SEC-10, R129).
 *
 * A field of a person's record ({@see PersonRecordResource}) is always there only where it says
 * {@see AlwaysPresent}; any other may be left out, where the caller may not see its visibility class, the
 * caller is not signed in and the person is not its own, or it holds a record that is not given. A field of any other resource is always there but where it says
 * {@see MayBeLeftOut}, or {@see ReadAlone}, which a row of a list leaves out. A field marked
 * {@see IncludeDependent} is never always there, since only a read that sent `include` carries it, nor
 * is one marked {@see ShownWith}, which only a caller who holds its permission is given, nor one that mentions an
 * integration key, which only a person signed in and a key are given. A field that is
 * always there and cannot be written, because the caller may not see it or the record it holds is not
 * given, makes the record that holds it not given, unless it is a
 * nullable field of a resource that is not a person's, which is then answered null. A whole answer that
 * is not given is refused, naming the permission that would show what the caller may not see, as an id
 * that names nothing is, and the write behind it is rolled back.
 *
 * From the same rule, what a caller must see of a person for a record of a class to be given at all
 * ({@see self::classesToGive()}): the step for records asks it of an operation whose answer is one
 * person's record, before the operation runs, so a caller who would be refused at the end is refused at
 * the start, and nothing the operation would refuse or write tells them more.
 */
final readonly class FieldPresence
{
    /**
     * Whether the field is in every answer that carries the record holding it, so the contract
     * requires it.
     *
     * @param  \ReflectionProperty  $property  The field.
     * @param  bool  $ofPerson  Whether the record that holds it is a person's.
     */
    public static function alwaysThere(\ReflectionProperty $property, bool $ofPerson): bool
    {
        if ($property->getAttributes(IncludeDependent::class) !== [] || $property->getAttributes(ShownWith::class) !== []) {
            // Given only by a read that sent `include`, or only to a caller who holds a permission.
            return false;
        }
        $references = $property->getAttributes(References::class);
        if ($references !== [] && $references[0]->newInstance()->type === References::INTEGRATION_KEY) {
            // An integration key is named only to a person signed in and to a key.
            return false;
        }

        return $ofPerson
            ? $property->getAttributes(AlwaysPresent::class) !== []
            : $property->getAttributes(MayBeLeftOut::class) === [] && $property->getAttributes(ReadAlone::class) === [];
    }

    /**
     * Whether a field that cannot be written makes the record holding it not given: a field that is
     * always there, but for a nullable one of a resource that is not a person's, which is written null.
     *
     * @param  \ReflectionProperty  $property  The field.
     * @param  bool  $ofPerson  Whether the record that holds it is a person's.
     */
    public static function withholdsItsRecord(\ReflectionProperty $property, bool $ofPerson): bool
    {
        return self::alwaysThere($property, $ofPerson) && ($ofPerson || ! (bool) $property->getType()?->allowsNull());
    }

    /**
     * The private visibility classes a caller must see of a record's person for a record of the class to be given:
     * the classes of a person's record's fields that are always there, with those of each record such a
     * field always holds, judged for the same person. A field that may be null is not followed, since
     * null is written as it is and what it holds when it is not null may be another person's. A class
     * that is not a person's record gives none of its own, and its fields that withhold it are followed.
     *
     * @param  string  $class  The resource class.
     * @param  list<string>  $seen  The classes already being asked about, so a record that holds itself ends.
     * @return list<VisibilityClass> Each once; none for a record given to every caller.
     */
    public static function classesToGive(string $class, array $seen = []): array
    {
        if (in_array($class, $seen, true) || ! class_exists($class) || is_a($class, \UnitEnum::class, true)
            || is_a($class, \DateTimeInterface::class, true) || $class === PublicId::class) {
            return [];
        }
        $reflection = new \ReflectionClass($class);
        $isPerson = $reflection->implementsInterface(PersonRecordResource::class);
        $classes = [];
        foreach ($reflection->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic() || ! self::withholdsItsRecord($property, $isPerson)) {
                continue;
            }
            foreach ($property->getAttributes(Visibility::class) as $visibility) {
                $found = $visibility->newInstance()->class;
                $classes[$found->value] = $found;
            }
            $type = $property->getType();
            if ($type instanceof \ReflectionNamedType && ! $type->isBuiltin() && ! $type->allowsNull()) {
                foreach (self::classesToGive($type->getName(), [...$seen, $class]) as $found) {
                    $classes[$found->value] = $found;
                }
            }
        }

        return array_values($classes);
    }
}
