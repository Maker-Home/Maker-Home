<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\ApiClient\RosterScope;

/**
 * How a page says a program's roster scope (docs/design.md EVT-1): whom its classes' instructors see,
 * the people registered for their classes, or with them the members who have not completed the program.
 * A new program starts on the first.
 */
final readonly class RosterScopeWords
{
    /** Each scope a program can take, by its value, with what its choice says, in the order offered. */
    public const array CHOICES = [
        'registered' => 'People registered for their classes',
        'notCompleted' => 'Members who have not completed the program',
    ];

    /**
     * What a choice or a program's page says of a scope; a value not offered is said as the first, which
     * the server reads it as.
     *
     * @param  RosterScope|string  $scope  The scope, as the program answers it.
     */
    public static function name(RosterScope|string $scope): string
    {
        return self::CHOICES[self::value($scope)] ?? self::CHOICES[RosterScope::Registered->value];
    }

    /**
     * The scope's value, as a form sends it.
     *
     * @param  RosterScope|string  $scope  The scope, as the program answers it.
     */
    public static function value(RosterScope|string $scope): string
    {
        return $scope instanceof RosterScope ? $scope->value : $scope;
    }

    /**
     * What a program's page says of its scope: "Roster scope: People registered for their classes".
     *
     * @param  RosterScope|string  $scope  The scope, as the program answers it.
     */
    public static function line(RosterScope|string $scope): string
    {
        return 'Roster scope: '.self::name($scope);
    }
}
