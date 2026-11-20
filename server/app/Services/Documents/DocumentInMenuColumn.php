<?php

declare(strict_types=1);

namespace App\Services\Documents;

use App\Models\Documents\DocumentVersion;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether a document keeps its own audience and whether it is listed in the menu yet
 * (docs/design.md CNT-7), by asking for `documents.in_menu`, which the same migration adds, and keeps the
 * answer once it is yes: a migration is never taken back, so the column stays. Until the migration has run,
 * the audience is still each version's: it is read from a document's newest version, a new version carries
 * the audience of the one before, every document answers that it is listed, and its audience and its place
 * in the menu are not changed, so a server whose code is newer than its database keeps showing each document
 * to the people it was for and never to everyone. Each time it asks, it tells the model of a version what it
 * found, so a version written meanwhile declares the audience it is written with.
 */
final class DocumentInMenuColumn
{
    /** Whether the column was found. */
    private bool $found = false;

    /**
     * @param  ConnectionResolverInterface  $connections  The database asked. Its default connection is asked at each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Whether the column is there, asked until it is found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The column is asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('documents', 'in_menu');
            DocumentVersion::keepsAudience(! $this->found);
        }

        return $this->found;
    }
}
