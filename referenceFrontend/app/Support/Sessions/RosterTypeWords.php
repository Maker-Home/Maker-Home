<?php

declare(strict_types=1);

namespace App\Support\Sessions;

use App\ApiClient\RosterType;
use App\Support\Api\ShownRefusal;

/**
 * How a page says a program's roster type (docs/design.md EVT-1): the page its classes' instructors use
 * for each class's people, one of those listRosterTypes declares, said by its name. A key the server
 * keeps but no longer declares is said by its key, with the sentence that its classes use the standard
 * roster. The names are the server's; nothing here knows a type but the standard roster, which a new
 * program starts on.
 */
final readonly class RosterTypeWords
{
    /** The key of the standard roster: what a new program starts on, and what a class falls back to. */
    public const string STANDARD = 'standard';

    /** What a choice of a key that is not declared is marked with. */
    public const string NOT_INSTALLED_MARK = '(not installed)';

    /**
     * A type's name, as listRosterTypes gives it.
     *
     * @param  string  $key  The type's key.
     * @param  list<RosterType>|ShownRefusal  $types  The declared types, or the list's refusal.
     * @return ?string Null where the list was refused or does not hold the key.
     */
    public static function name(string $key, array|ShownRefusal $types): ?string
    {
        foreach ($types instanceof ShownRefusal ? [] : $types as $type) {
            if ($type->key === $key) {
                return $type->name;
            }
        }

        return null;
    }

    /**
     * What a program's page says of its type: "Roster: Onboarding".
     *
     * @param  string  $name  The type's name, or its key where no name can be read.
     */
    public static function line(string $name): string
    {
        return 'Roster: '.$name;
    }

    /**
     * What a page says of a key that is not declared: "Roster: {key}. This roster type is not
     * installed, so its classes use the standard roster."
     *
     * @param  string  $key  The key the program keeps.
     */
    public static function notInstalled(string $key): string
    {
        return self::line($key).'. This roster type is not installed, so its classes use the standard roster.';
    }

    /**
     * What the admin's attendance page of a class says under its title where its instructors use
     * another type than the standard roster: "Its instructors use Onboarding."
     *
     * @param  string  $name  The type's name.
     */
    public static function inForce(string $name): string
    {
        return 'Its instructors use '.$name.'.';
    }
}
