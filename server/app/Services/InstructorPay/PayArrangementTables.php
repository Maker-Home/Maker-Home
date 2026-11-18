<?php

declare(strict_types=1);

namespace App\Services\InstructorPay;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionInterface;

/**
 * Asks the database whether the pay arrangements' tables are there yet (docs/design.md INS-3), and keeps
 * the answer once it is yes: a migration is never taken back, so the tables stay. The three are made by
 * one migration, so the last of them made answers for all. Until it has run, a course and a class are
 * read as before, with no arrangement set and equal shares, so a server whose code is newer than its
 * database still answers them.
 */
final class PayArrangementTables
{
    /** Whether the tables were found. */
    private bool $found = false;

    /**
     * @param  ConnectionInterface  $database  The database asked.
     */
    public function __construct(private readonly ConnectionInterface $database) {}

    /**
     * Whether the tables are there, asked until they are found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function areThere(): bool
    {
        if (! $this->found) {
            if (! $this->database instanceof Connection) {
                throw new \LogicException('The tables are asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->database->getSchemaBuilder()->hasTable('event_pay_shares');
        }

        return $this->found;
    }
}
