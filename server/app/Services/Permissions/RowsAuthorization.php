<?php

declare(strict_types=1);

namespace App\Services\Permissions;

use App\Enums\Catalogue\HoldingLimitType;
use Illuminate\Database\Query\Builder;

/**
 * The rows of a list a caller reaches, as the list form of a type's read rule (docs/design.md PRM-5,
 * PRM-15, API-5): every row for a caller who holds the list's permission for every record; otherwise the
 * rows under the limits their limited holdings name, the rows of a program limit's students, and their own
 * rows where the list's mine twin is built in for its holder. A list puts it into its query, so rows are
 * cut in SQL before the page is cut, and neither a count nor an empty page tells of a row left out. It is
 * answered by the permission function ({@see PermissionFunction::getRowsAuthorization()}) and asks nothing per row.
 */
final readonly class RowsAuthorization
{
    /**
     * @param  bool  $every  Whether every row is reached.
     * @param  array<string, list<string>>  $limits  The public ids each limit type other than a program names, by the type's value.
     * @param  array<int, list<int>>  $students  The row keys of the people reached as students, by the row key of the program whose limit reaches them.
     * @param  list<int>  $own  The row key of the caller's own person, where their own rows are reached; otherwise none.
     */
    private function __construct(
        public bool $every,
        public array $limits,
        public array $students,
        public array $own,
    ) {}

    /**
     * Every row.
     */
    public static function every(): self
    {
        return new self(true, [], [], []);
    }

    /**
     * No row.
     */
    public static function none(): self
    {
        return new self(false, [], [], []);
    }

    /**
     * The rows that some limits, some programs' students and the caller's own person reach.
     *
     * @param  array<string, list<string>>  $limits  The public ids each limit type other than a program names, by the type's value.
     * @param  array<int, list<int>>  $students  The people reached as students, by program row key.
     * @param  list<int>  $own  The caller's own person's row key, or none.
     */
    public static function limited(array $limits, array $students, array $own): self
    {
        return new self(false, array_filter($limits, static fn (array $ids): bool => $ids !== []), array_filter($students, static fn (array $keys): bool => $keys !== []), $own);
    }

    /**
     * Whether no row at all is reached.
     */
    public function isNothingAuthorized(): bool
    {
        return ! $this->every && $this->limits === [] && $this->students === [] && $this->own === [];
    }

    /**
     * The public ids the limits of one type name: none for a caller who holds no such limit.
     *
     * @param  HoldingLimitType  $type  The type of limit; a program's limits are answered by {@see students}.
     * @return list<string>
     */
    public function limitIds(HoldingLimitType $type): array
    {
        return $this->limits[$type->value] ?? [];
    }

    /**
     * The row keys of every person reached as a student or as the caller themselves, each once, in order.
     *
     * @return list<int>
     */
    public function peopleKeys(): array
    {
        $keys = $this->own;
        foreach ($this->students as $students) {
            array_push($keys, ...$students);
        }
        $keys = array_values(array_unique($keys));
        sort($keys);

        return $keys;
    }

    /**
     * Keep a query of records of one person each to the rows reached by their person: a program limit's
     * students and the caller's own. A limit of another type reaches no record of a person by itself, so a
     * record type that is also under a limit adds its own condition beside this one.
     *
     * @param  Builder  $query  The query; changed in place.
     * @param  string  $personColumn  The qualified column that holds each row's person's row key.
     */
    public function keepPeople(Builder $query, string $personColumn): void
    {
        if ($this->every) {
            return;
        }
        $keys = $this->peopleKeys();
        if ($keys === []) {
            $query->whereRaw('false');

            return;
        }
        $query->whereIn($personColumn, $keys);
    }
}
