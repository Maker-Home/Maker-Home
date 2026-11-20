<?php

declare(strict_types=1);

namespace App\Services\IncomingWebhooks;

use App\Contracts\IncomingWebhooks\SenderCallIds;
use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Asks the database once a process whether `incoming_webhooks` has its column for the sender's id, and
 * keeps the answer once it is there: a migration is never taken back, so the column stays.
 */
final class SenderCallIdColumn implements SenderCallIds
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
    #[\Override]
    public function areKept(): bool
    {
        if (! $this->found) {
            if (! $this->connections->connection() instanceof Connection) {
                throw new \LogicException('The column is asked about through one of Laravel\'s connections.');
            }
            $this->found = $this->connections->connection()->getSchemaBuilder()->hasColumn('incoming_webhooks', 'sender_call_id');
        }

        return $this->found;
    }
}
