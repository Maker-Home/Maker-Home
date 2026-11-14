<?php

declare(strict_types=1);

namespace App\Support\Contract;

use App\Contracts\PersonRecordAnswer;

/**
 * Whether a field of an answer is always in it: the one rule the contract writes as `required` and the
 * answer writer keeps (docs/design.md API-1, SEC-10, R129).
 *
 * A field of a person's record ({@see PersonRecordAnswer}) is always there only where it says
 * {@see AlwaysPresent}; any other may be left out, where the caller may not see its visibility class or
 * it holds a record that is not given. A field of any other resource is always there but where it says
 * {@see MayBeLeftOut}. A field that is always there and cannot be written, because the caller may not
 * see it or the record it holds is not given, makes the record that holds it not given, unless it is a
 * nullable field of a resource that is not a person's, which is then answered null. A whole answer that
 * is not given is answered as not found, and the write behind it is rolled back.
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
        return $ofPerson
            ? $property->getAttributes(AlwaysPresent::class) !== []
            : $property->getAttributes(MayBeLeftOut::class) === [];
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
}
