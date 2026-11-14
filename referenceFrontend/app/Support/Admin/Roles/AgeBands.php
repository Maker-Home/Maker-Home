<?php

declare(strict_types=1);

namespace App\Support\Admin\Roles;

use App\ApiClient\Permission;
use App\ApiClient\Relationship;

/**
 * The age bands as a permission screen shows them, read only (docs/design.md AGE-2, AGE-3, PRM-9): the
 * bands the setting `ageBands` draws, each from the age it starts at to the year before the next one
 * starts, and the permissions of the catalogue that a relationship tied to a person under 18 gives.
 * Nothing is worked out here but the words: the lines are the setting's, the permissions the API's.
 */
final readonly class AgeBands
{
    /** The setting the bands are. */
    public const string SETTING = 'ageBands';

    /** @var list<Relationship> The relationships of the catalogue that hold only while a person is under 18 (PRM-15, AGE-8). */
    public const array UNDER_18 = [Relationship::HouseholdUnder18, Relationship::Guardian, Relationship::Child];

    /**
     * @param  list<string>  $bands  Each band in words, youngest first; empty when the setting cannot be read as bands.
     * @param  list<array{permission: Permission, relationships: list<Relationship>}>  $byAge  Each permission a relationship tied to age gives, with those relationships.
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
            $tied = array_values(array_filter(
                array_map(static fn (Relationship|string $relationship): ?Relationship => $relationship instanceof Relationship ? $relationship : Relationship::tryFrom($relationship), $permission->relationships),
                static fn (?Relationship $relationship): bool => $relationship !== null && in_array($relationship, self::UNDER_18, true),
            ));
            if ($tied !== []) {
                $byAge[] = ['permission' => $permission, 'relationships' => $tied];
            }
        }

        return new self(self::words($starts), $byAge);
    }

    /**
     * What a relationship tied to age means, in words.
     *
     * @param  Relationship  $relationship  One of {@see self::UNDER_18}.
     */
    public static function meaning(Relationship $relationship): string
    {
        return match ($relationship) {
            Relationship::HouseholdUnder18 => 'Someone in the household not known to be 18 or over',
            Relationship::Guardian => 'A guardian, for their child under 18',
            Relationship::Child => 'A child under 18, for their guardian',
            default => $relationship->value,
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
