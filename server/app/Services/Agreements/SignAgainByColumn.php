<?php

declare(strict_types=1);

namespace App\Services\Agreements;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;

/**
 * Asks the database whether a version of an agreement keeps the day by which everyone must sign it again
 * yet (docs/design.md AGR-3), and keeps the answer once it is yes: a migration is never taken back, so the
 * column stays. Until the migration that adds it has run, no version requires everyone to sign again, a
 * version is published without the day, and every signature is judged as it was before, so a server whose
 * code is newer than its database keeps publishing versions and judging who is current.
 */
final class SignAgainByColumn
{
    /** Whether the column was found. */
    private bool $found = false;

    /**
     * @param  ConnectionInterface  $database  The database asked.
     */
    public function __construct(private readonly ConnectionInterface $database) {}

    /**
     * Whether the column is there, asked until it is found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function isThere(): bool
    {
        if (! $this->found) {
            if (! $this->database instanceof Connection) {
                throw new \LogicException('The column is asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->database->getSchemaBuilder()->hasColumn('agreement_versions', 'sign_again_by');
        }

        return $this->found;
    }
}
