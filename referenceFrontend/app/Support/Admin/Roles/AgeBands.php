<?php

declare(strict_types=1);

namespace App\Support\Admin\Roles;

use App\ApiClient\Permission;
use App\ApiClient\Relationship;

/**
 * The age bands as a permission screen shows them, read only (docs/design.md AGE-2, AGE-3, PRM-9): the
 * bands the setting `ageBands` draws, each from the age it starts at to the year before the next one
 * starts, and the permissions of the catalogue that a relationship tied to a person under 18 gives.
 * Nothing is worked out here but the words: the lines are the setting's, and which relationships hold
 * only while a person is under 18 is the catalogue's answer (`relationshipsUnder18`, PRM-15, AGE-8).
 */
final readonly class AgeBands
{
    /** The setting the bands are. */
    public const string SETTING = 'ageBands';

    /**
     * @param  list<string>  $bands  Each band in words, youngest first; empty when the setting cannot be read as bands.
     * @param  list<array{permission: Permission, relationships: list<Relationship|string>}>  $byAge  Each permission a relationship tied to age gives, with those relationships.
     */
    public function __construct(
        public array $bands,
        public array $byAge,
    ) {}

    /**
     * The bands and the permissions.
     *
     * @param  string|int|float|bool|array<mixed>|\stdClass|null  $starts  The setting's value: the age each band starts at, youngest first.
     * @param  list<Permission>  $catalogue  The catalogue of permissions.
     */
    public static function of(string|int|float|bool|array|\stdClass|null $starts, array $catalogue): self
    {
        $byAge = [];
        foreach ($catalogue as $permission) {
            if ($permission->relationshipsUnder18 !== []) {
                $byAge[] = ['permission' => $permission, 'relationships' => $permission->relationshipsUnder18];
            }
        }

        return new self(self::words($starts), $byAge);
    }

    /**
     * What a relationship tied to age means, in words: a relationship this page has no words for, one a
     * newer server may add, is shown by its key.
     *
     * @param  Relationship|string  $relationship  A relationship the catalogue says holds only under 18.
     */
    public static function meaning(Relationship|string $relationship): string
    {
        return match ($relationship) {
            Relationship::HouseholdUnder18 => 'A household member under 18, or with no date of birth on record',
            Relationship::Guardian => 'A guardian, for their child under 18',
            Relationship::Child => 'A child under 18, for their guardian',
            default => $relationship instanceof Relationship ? $relationship->value : $relationship,
        };
    }

    /**
     * Each band in words.
     *
     * @param  string|int|float|bool|array<mixed>|\stdClass|null  $starts  The setting's value.
     * @return list<string>
     */
    private static function words(string|int|float|bool|array|\stdClass|null $starts): array
    {
        if (! is_array($starts) || ! array_is_list($starts) || $starts === []) {
            return [];
        }
        $words = [];
        foreach ($starts as $index => $from) {
            $next = $starts[$index + 1] ?? null;
            if (! is_int($from) || ($next !== null && ! is_int($next))) {
                return [];
            }
            $words[] = match (true) {
                $next === null => $from.' and over',
                $from === 0 => 'Under '.$next,
                $next - 1 === $from => (string) $from,
                default => $from.' to '.($next - 1),
            };
        }

        return $words;
    }
}
