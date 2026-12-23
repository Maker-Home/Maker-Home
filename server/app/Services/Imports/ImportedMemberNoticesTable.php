<?php

declare(strict_types=1);

namespace App\Services\Imports;

use App\Enums\WorkingTable;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Whether the table of notices sent to members brought by the import is there (MIG-24), so that code newer
 * than its database runs against one without it. The answer is kept once it is yes: a migration is never
 * taken back, so the table stays.
 */
final class ImportedMemberNoticesTable
{
    /** Whether the table was found. */
    private bool $found = false;

    /**
     * @param  ConnectionResolverInterface  $connections  The database asked. Its default connection is asked at each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Whether the table is there, asked until it is found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The table is asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasTable(WorkingTable::ImportedMemberNotices->value);
        }

        return $this->found;
    }
}
