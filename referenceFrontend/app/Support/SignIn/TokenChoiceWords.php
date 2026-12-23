<?php

declare(strict_types=1);

namespace App\Support\SignIn;

use App\ApiClient\Area;
use App\ApiClient\PersonalTokenScope;
use App\ApiClient\Scope;
use App\Support\Admin\Words;

/**
 * What a personal token can do, in words, from the server's list of the choices (API-18,
 * `listPersonalTokenScopes`): everything its person can do, or the areas chosen in the server's order, each
 * read or read and changed, ending with the admin work where that is chosen. The page keeps no list of areas
 * or scopes of its own: an entry is an area's where the server gives it an area, and an entry with no area
 * that is not everything is a choice on its own, as the admin work is. So a scope the server adds later is
 * drawn without a change here. A value the list does not hold, where the list could not be read, is put in
 * words by its name.
 */
final readonly class TokenChoiceWords
{
    /** The value of a token that does everything its person can do. */
    public const string EVERYTHING = 'everything';

    /**
     * @param  list<PersonalTokenScope>  $choices  The server's list, in its order: empty where the list could not be read.
     */
    public function __construct(private array $choices) {}

    /**
     * Whether a token's scopes narrow it, so that saying them needs the server's list.
     *
     * @param  array<array-key, \BackedEnum|string>  $scopes  The token's scopes, as the API answers them.
     */
    public static function narrowed(array $scopes): bool
    {
        $values = array_map(self::valueOf(...), $scopes);

        return $values !== [] && ! in_array(self::EVERYTHING, $values, true);
    }

    /**
     * What a token can do: "Everything you can do", or "Events: read and change. Money: read." ending
     * ", with your admin work." where that was chosen.
     *
     * @param  array<array-key, \BackedEnum|string>  $scopes  The token's scopes, as the API answers them.
     * @param  bool  $own  Whether the person reading made the token: "you" and "your", or "they" and "their".
     */
    public function say(array $scopes, bool $own): string
    {
        if (! self::narrowed($scopes)) {
            return $own ? 'Everything you can do' : 'Everything they can do';
        }
        $values = array_map(self::valueOf(...), $scopes);
        $said = [];
        $areas = [];
        $alone = [];
        foreach ($this->choices as $choice) {
            $value = self::valueOf($choice->scope);
            if (! in_array($value, $values, true)) {
                continue;
            }
            $said[] = $value;
            $area = self::areaOf($choice);
            if ($area === null) {
                $alone[] = $choice;

                continue;
            }
            if ($choice->changes || ! isset($areas[$area])) {
                $areas[$area] = self::areaName($area).($choice->changes ? ': read and change' : ': read');
            }
        }
        $lines = array_values($areas);
        foreach ($values as $value) {
            if (! in_array($value, $said, true)) {
                $lines[] = Words::of($value);
            }
        }
        $sentence = implode('. ', $lines);
        foreach ($alone as $choice) {
            $words = self::aloneWords($choice, $own);
            $sentence = $sentence === '' ? ucfirst($words) : $sentence.', with '.$words;
        }

        return $sentence.'.';
    }

    /**
     * The areas of the choice, in the server's order, each with the entry that reads it and the one that
     * changes it, where the server gives them.
     *
     * @return list<array{area: string, name: string, meaning: string, read: ?PersonalTokenScope, change: ?PersonalTokenScope}>
     */
    public function areas(): array
    {
        $areas = [];
        foreach ($this->choices as $choice) {
            $area = self::areaOf($choice);
            if ($area === null) {
                continue;
            }
            $row = $areas[$area] ?? ['area' => $area, 'name' => self::areaName($area), 'meaning' => '', 'read' => null, 'change' => null];
            $row[$choice->changes ? 'change' : 'read'] = $choice;
            if ($row['meaning'] === '' || ! $choice->changes) {
                $row['meaning'] = $choice->meaning;
            }
            $areas[$area] = $row;
        }

        return array_values($areas);
    }

    /**
     * The entries of the choice that stand alone, with no area, everything aside: the admin work.
     *
     * @return list<PersonalTokenScope>
     */
    public function alone(): array
    {
        return array_values(array_filter($this->choices, static fn (PersonalTokenScope $choice): bool => self::areaOf($choice) === null && self::valueOf($choice->scope) !== self::EVERYTHING));
    }

    /**
     * Why an entry of an area cannot be chosen: "You can't change certifications yourself."
     *
     * @param  PersonalTokenScope  $choice  The entry the person cannot use now.
     */
    public static function cannot(PersonalTokenScope $choice): string
    {
        $area = self::areaOf($choice) ?? '';
        $what = $area === Area::System->value ? 'the system' : mb_strtolower(Words::of($area));

        return 'You can\'t '.($choice->changes ? 'change ' : 'read ').$what.' yourself.';
    }

    /**
     * An area's name, as the roles page names it.
     *
     * @param  string  $area  The area's value.
     */
    public static function areaName(string $area): string
    {
        return ucfirst($area);
    }

    /**
     * The value of a scope, as the client decoded it.
     *
     * @param  \BackedEnum|string  $scope  A case of the scopes or the areas, or a value the client did not know.
     */
    public static function valueOf(\BackedEnum|string $scope): string
    {
        return $scope instanceof \BackedEnum ? (string) $scope->value : $scope;
    }

    /**
     * The area an entry is for; null for everything and for an entry that stands alone.
     *
     * @param  PersonalTokenScope  $choice  The entry.
     */
    private static function areaOf(PersonalTokenScope $choice): ?string
    {
        return $choice->area === null ? null : self::valueOf($choice->area);
    }

    /**
     * An entry that stands alone, in words: the admin work, or the entry's name for one the page has no
     * words of its own for.
     *
     * @param  PersonalTokenScope  $choice  The entry.
     * @param  bool  $own  Whether the person reading made the token.
     */
    private static function aloneWords(PersonalTokenScope $choice, bool $own): string
    {
        return $choice->scope === Scope::RolePowers
            ? ($own ? 'your admin work' : 'their admin work')
            : mb_strtolower(Words::of(self::valueOf($choice->scope)));
    }
}
