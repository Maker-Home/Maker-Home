<?php

declare(strict_types=1);

namespace App\Services\Certifications;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether `certifications` keeps what a certification carries yet (docs/design.md PRM-3,
 * PRM-5), and keeps the answer once it is yes: a migration is never taken back, so the columns stay. The
 * migration adds `permissions_within` last, so that column says the levels are there too. Until it has
 * run, a certification is made without them and carries nothing, so a server whose code is newer than its
 * database keeps making certifications.
 */
final class PermissionsColumns
{
    /** Whether the columns were found. */
    private bool $found = false;

    /**
     * @param  ConnectionResolverInterface  $connections  The database asked. Its default connection is asked at each call.
     */
    public function __construct(private readonly ConnectionResolverInterface $connections) {}

    /**
     * Whether the columns are there, asked until they are found.
     *
     * @throws \LogicException When the connection is not one of Laravel's.
     */
    public function areThere(): bool
    {
        if (! $this->found) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The columns are asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('certifications', 'permissions_within');
        }

        return $this->found;
    }
}
