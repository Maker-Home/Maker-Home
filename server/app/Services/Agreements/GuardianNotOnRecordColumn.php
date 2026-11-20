<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether a signature keeps whether a parent or guardian not on record signed it yet
 * (docs/design.md AGR-6, AGR-8), and keeps the answer once it is yes: a migration is never taken back, so
 * the column stays. Until the migration that adds it has run, a signature is recorded without it, none is
 * so marked, and every signature is judged as it was before.
 */
final class GuardianNotOnRecordColumn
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
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('agreement_signatures', 'signed_by_guardian_not_on_record');
        }

        return $this->found;
    }
}
