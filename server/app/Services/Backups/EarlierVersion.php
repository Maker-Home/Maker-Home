<?php

declare(strict_types=1);

namespace App\Services\Backups;

use App\Services\Database\MigrationCatalogue;
use Illuminate\Database\Connection;

/**
 * Whether a database was made by an earlier version of the code (docs/design.md OPS-35): the migrations
 * this code has that the database's own record of migrations lacks. The restore test and the putting
 * back of stored files read a database by the names this code has, so on a database that lacks one of its
 * migrations they would fail inside a query, in a way a real failure could not be told from; each asks
 * here first and stops before it reads a row. A backup is restored and tested with the version that made
 * it.
 */
final readonly class EarlierVersion
{
    /** Laravel's record of the migrations a database has applied. */
    private const string RECORD = 'migrations';

    /**
     * @param  MigrationCatalogue  $catalogue  The migrations this code has.
     */
    public function __construct(private MigrationCatalogue $catalogue) {}

    /**
     * The migrations this code has that a database has not applied, in the order they would apply. Empty
     * where the database has none of them to lack, and also where it holds no record of its migrations at
     * all, which its caller says in words of its own.
     *
     * @param  Connection  $database  The database, a restored one or the one the server runs on.
     * @return list<string> The migrations, by name.
     */
    public function lacking(Connection $database): array
    {
        if (! $database->getSchemaBuilder()->hasTable(self::RECORD)) {
            return [];
        }
        $applied = array_map(static fn (mixed $name): string => is_string($name) ? $name : '', $database->table(self::RECORD)->pluck('migration')->all());

        return array_values(array_diff(array_keys($this->catalogue->files()), $applied));
    }
}
