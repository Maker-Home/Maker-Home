<?php

declare(strict_types=1);

namespace App\Services\Audit;

use Illuminate\Database\Connection;

/**
 * Which names the audit trail's columns have in a database: the names they have now, or the ones they
 * had before the word kind became type. A fresh install runs every migration on the code of today, and
 * the migrations before the rename write entries, so the writer asks here which names to write. It asks
 * each database once it finds the new names, and asks again until it does: a migration is never taken
 * back, so the new names stay. A test's scratch database is a database of its own.
 *
 * It says the same way whether the trail has the column of the transaction an entry was committed in,
 * which the migrations before the one that adds it cannot write.
 */
final class AuditTrailColumns
{
    /** @var array<string, string> The four columns whose names changed: their name now to their name before. */
    public const array BEFORE = [
        'type' => 'kind',
        'actor_type' => 'actor_kind',
        'credential_type' => 'credential_kind',
        'record_type' => 'record_kind',
    ];

    /** @var array<string, true> The databases, by name, where the trail has its new names. */
    private array $renamed = [];

    /** @var array<string, true> The databases, by name, where the trail has the column of the transaction. */
    private array $stamped = [];

    /**
     * Whether the trail of the connection's database has its columns under their new names.
     *
     * @param  Connection  $connection  The connection whose database is asked.
     */
    public function areRenamed(Connection $connection): bool
    {
        $database = $connection->getDatabaseName();
        if (! isset($this->renamed[$database]) && $connection->getSchemaBuilder()->hasColumn(WriteGuard::AUDIT_ENTRIES, 'type')) {
            $this->renamed[$database] = true;
        }

        return isset($this->renamed[$database]);
    }

    /**
     * Whether the trail of the connection's database has the column of the transaction an entry was
     * committed in.
     *
     * @param  Connection  $connection  The connection whose database is asked.
     */
    public function hasTransactionId(Connection $connection): bool
    {
        $database = $connection->getDatabaseName();
        if (! isset($this->stamped[$database]) && $connection->getSchemaBuilder()->hasColumn(WriteGuard::AUDIT_ENTRIES, 'transaction_id')) {
            $this->stamped[$database] = true;
        }

        return isset($this->stamped[$database]);
    }

    /**
     * A row for one of the trail's tables under the names its database has.
     *
     * @param  Connection  $connection  The connection the row is written through.
     * @param  array<string, mixed>  $row  The row under the names of today.
     * @return array<string, mixed>
     */
    public function named(Connection $connection, array $row): array
    {
        if ($this->areRenamed($connection)) {
            return $row;
        }
        $named = [];
        foreach ($row as $column => $value) {
            $named[self::BEFORE[$column] ?? $column] = $value;
        }

        return $named;
    }
}
