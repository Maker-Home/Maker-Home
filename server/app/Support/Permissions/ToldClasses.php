<?php

declare(strict_types=1);

namespace App\Support\Permissions;

use App\Contracts\Permissions\PersonDisclosure;
use App\Enums\Catalogue\VisibilityClass;

/**
 * Whether a caller may be told what a record tells of a person (docs/design.md SEC-10, R106): the one
 * rule, asked by the permission function for a record a path names ({@see PersonDisclosure}) and by a list
 * for each of its items, so the two never disagree. It holds when the caller may see every class told.
 */
final class ToldClasses
{
    /**
     * Whether every class told is among those the caller may see on the person.
     *
     * @param  list<VisibilityClass>  $told  What the record tells of the person.
     * @param  list<VisibilityClass>  $visible  What the caller may see on that person.
     */
    public static function isAllVisible(array $told, array $visible): bool
    {
        return array_diff(
            array_map(static fn (VisibilityClass $class): string => $class->value, $told),
            array_map(static fn (VisibilityClass $class): string => $class->value, $visible),
        ) === [];
    }
}
