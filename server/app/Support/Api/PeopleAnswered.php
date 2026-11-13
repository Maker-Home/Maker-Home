<?php

declare(strict_types=1);

namespace App\Support\Api;

use App\Contracts\PersonRecordAnswer;
use Illuminate\Http\Request;

/**
 * How many people an operation's answer held (docs/design.md REP-7, AUD-2): the distinct people whose
 * records ({@see PersonRecordAnswer}) the answer writer wrote, anywhere in the answer, a page's items
 * included. The writer keeps it on the request, and the transaction step reads it to record a key's
 * export before the transaction commits.
 */
final readonly class PeopleAnswered
{
    /** The request attribute it is kept under. */
    private const string ATTRIBUTE = 'mh.peopleAnswered';

    /**
     * Count the people in what an operation returned, and keep the count on its request.
     *
     * @param  object  $result  The resource the operation returned.
     * @param  Request  $request  The request.
     */
    public static function count(object $result, Request $request): void
    {
        $people = [];
        self::walk($result, $people);
        $request->attributes->set(self::ATTRIBUTE, count($people));
    }

    /**
     * How many people the answer to a request held; none when no answer was written with a body.
     *
     * @param  Request  $request  The request.
     */
    public static function of(Request $request): int
    {
        $count = $request->attributes->get(self::ATTRIBUTE);

        return is_int($count) ? $count : 0;
    }

    /**
     * Walk a value, noting each person whose record it holds.
     *
     * @param  object|array<mixed>|scalar|null  $value  A resource, a list or map of them, or a plain value.
     * @param  array<string, true>  $people  The people found so far, by public id.
     */
    private static function walk(mixed $value, array &$people): void
    {
        if (is_array($value)) {
            foreach ($value as $item) {
                self::walk($item, $people);
            }

            return;
        }
        if (! is_object($value) || $value instanceof \DateTimeInterface || $value instanceof \UnitEnum) {
            return;
        }
        if ($value instanceof PersonRecordAnswer) {
            $people[$value->belongsTo()->value] = true;
        }
        foreach ((new \ReflectionObject($value))->getProperties(\ReflectionProperty::IS_PUBLIC) as $property) {
            if (! $property->isStatic() && $property->isInitialized($value)) {
                self::walk($property->getValue($value), $people);
            }
        }
    }
}
