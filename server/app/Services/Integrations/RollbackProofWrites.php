<?php

declare(strict_types=1);

namespace App\Services\Integrations;

use Illuminate\Database\Connection;
use Illuminate\Database\ConnectionResolverInterface;

/**
 * Writes working state that must outlast the transaction it is written in (docs/design.md INT-11,
 * SEC-26): a provider's fault, and an incoming call refused at the door. Each is a fact about something
 * that happened, so it is kept when the operation or the job around it rolls back, which a refused call
 * and a provider that failed usually make it do.
 *
 * A write runs at once, and again just after each transaction around it rolls back, until it stands
 * outside every transaction that was undone. A transaction that commits keeps the first write, so a write
 * is never kept twice. Only working tables are written so: a record's change rolls back with its
 * operation.
 */
final readonly class RollbackProofWrites
{
    /**
     * @param  ConnectionResolverInterface  $connections  The database.
     */
    public function __construct(private ConnectionResolverInterface $connections) {}

    /**
     * Write now, and again after any rollback of the transactions around it.
     *
     * @param  \Closure(): void  $write  The write, through a working store; it is run again as it is.
     *
     * @throws \LogicException When the default connection is not one of Laravel's.
     */
    public function write(\Closure $write): void
    {
        $connection = $this->connections->connection();
        if (! $connection instanceof Connection) {
            throw new \LogicException('Writes that outlast a rollback need one of Laravel\'s connections.');
        }
        $write();
        if ($connection->transactionLevel() > 0) {
            $connection->afterRollBack(function () use ($write): void {
                $this->write($write);
            });
        }
    }
}
