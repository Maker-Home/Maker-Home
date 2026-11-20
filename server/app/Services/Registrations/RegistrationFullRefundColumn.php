<?php

declare(strict_types=1);

namespace App\Services\Registrations;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database whether a registration keeps the moment its full refund ran to when it was canceled
 * yet (docs/design.md EVT-7, EVT-8), and keeps the answer once it is yes: a migration is never taken back,
 * so the column stays. Until the migration that adds it has run, a cancel writes nothing of it, and the
 * registration is judged as one canceled before the column was there, so a server whose code is newer
 * than its database keeps canceling registrations.
 */
final class RegistrationFullRefundColumn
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
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('event_registrations', 'full_refund_until');
        }

        return $this->found;
    }
}
