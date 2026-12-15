<?php

declare(strict_types=1);

namespace App\Services\Documents;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether a program and a certification can carry documents yet (docs/design.md CNT-7;
 * docs/codingStandards.md, Code survives a pending migration), by asking for `program_documents` and
 * `certification_documents`, which one migration adds, and keeps the answer once it is yes: a migration is never
 * taken back, so the tables stay. Until the migration has run, nothing carries a document: each list is empty, no
 * document is written by a steward, a list sent is refused, and every document may be retired as before.
 */
final class AttachedDocumentsTables
{
    /** Whether the tables were found. */
    private bool $found = false;

    /**
     * @param  ConnectionResolverInterface  $connections  The database asked. Its default connection is asked at each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Whether both tables are there, asked until they are found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            $connection = $this->connections->connection();
            if (! $connection instanceof Connection) {
                throw new \LogicException('The tables are asked about through one of Laravel\'s connections.');
            }
            $schema = $connection->getSchemaBuilder();
            $this->found = $schema->hasTable('program_documents') && $schema->hasTable('certification_documents');
        }

        return $this->found;
    }
}
