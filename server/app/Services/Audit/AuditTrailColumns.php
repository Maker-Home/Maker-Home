<?php

declare(strict_types=1);

namespace App\Services\Audit;

use Illuminate\Database\Connection;

/**
 * Which names the audit trail's columns have in a database: the code's names, or the four that the
 * migrations before their rename to `type` give them (`kind` and its three compounds). A fresh install
 * runs every migration on the code of today, and the migrations before the rename write entries, so the
 * writer asks here which names to write. It asks each database until it finds the code's names, and no
 * more after: a migration is never taken back, so they stay. A test's scratch database is a database of
 * its own.
 *
 * It says the same way whether the trail has the column of the transaction an entry was committed in,
 * which the migrations before the one that adds it cannot write.
 */
final class AuditTrailColumns
{
    /** @var array<string, string> The four columns: the code's name to the name the earlier migrations give it. */
    public const array BEFORE = [
        'type' => 'kind',
        'actor_type' => 'actor_kind',
        'credential_type' => 'credential_kind',
        'record_type' => 'record_kind',
    ];

    /** @var array<string, true> The databases, by name, where the trail has the code's names. */
    private array $renamed = [];

    /** @var array<string, true> The databases, by name, where the trail has the column of the transaction. */
    private array $stamped = [];

    /**
     * Whether the trail of the connection's database has its columns under the code's names.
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
     * @param  array<string, mixed>  $row  The row under the code's names.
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
