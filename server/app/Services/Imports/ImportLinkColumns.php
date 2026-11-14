<?php

declare(strict_types=1);

namespace App\Services\Imports;

use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Eloquent\Builder as EloquentBuilder;
use Illuminate\Database\Query\Builder;

/**
 * Which of the later columns of the import's links are there to be read (codingStandards, Database
 * changes: code survives a pending migration). While the end of a link is not there, as when the code is
 * in place and its migration not yet applied, every link reads as live, nothing can be ended, and the
 * operations that end or settle a link by hand are refused; while the person of a membership record's
 * link is not there, it is neither written nor read, and a membership's link reads as naming no person.
 *
 * A column once seen is remembered for as long as this object lives; one not seen is asked about again,
 * so a migration applied while a worker runs is followed at its next read.
 */
final class ImportLinkColumns
{
    /** The column that says when a link ended. */
    private const string ENDED_AT = 'ended_at';

    /** The column that names the person of a membership record's link. */
    private const string PERSON_REFERENCE = 'person_reference';

    /** @var array<string, true> The columns seen, by name. */
    private array $seen = [];

    /**
     * @param  ConnectionInterface  $database  Asks the catalogue which columns are there.
     */
    public function __construct(private readonly ConnectionInterface $database) {}

    /**
     * Whether a link can end, and so whether an ended link is told from a live one.
     */
    public function ends(): bool
    {
        return $this->has(self::ENDED_AT);
    }

    /**
     * Whether a membership record's link keeps the source's id of its person.
     */
    public function keepsPerson(): bool
    {
        return $this->has(self::PERSON_REFERENCE);
    }

    /**
     * Keep a query over the links, or over a join that holds them as `import_links`, to those that still
     * lead to their records; every link does while its end cannot be read.
     *
     * @template TQuery of Builder|EloquentBuilder<\App\Models\Imports\ImportLink>
     *
     * @param  TQuery  $query  The query.
     * @param  string  $table  The name the links have in it.
     * @return TQuery
     */
    public function live(Builder|EloquentBuilder $query, string $table = 'import_links'): Builder|EloquentBuilder
    {
        if ($this->ends()) {
            $query->whereNull($table.'.'.self::ENDED_AT);
        }

        return $query;
    }

    /**
     * Whether a column of the links is there, remembered once seen.
     *
     * @param  string  $column  The column.
     */
    private function has(string $column): bool
    {
        if (isset($this->seen[$column])) {
            return true;
        }
        $row = $this->database->selectOne("select exists (select 1 from information_schema.columns where table_schema = current_schema() and table_name = 'import_links' and column_name = ?) as present", [$column]);
        if (is_object($row) && ($row->present ?? false) === true) {
            $this->seen[$column] = true;

            return true;
        }

        return false;
    }
}
