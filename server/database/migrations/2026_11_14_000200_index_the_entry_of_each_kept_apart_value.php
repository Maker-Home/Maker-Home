<?php

/*
 * An index on the entry each kept-apart value belongs to (docs/design.md AUD-7, AUD-9), so a page of the
 * audit trail finds the values of its own entries through the index and not by reading every kept-apart
 * value: PostgreSQL makes no index for a foreign key, and the table was made with none. It is built in a
 * deferred step, without locking the table against new values, first dropping an invalid one that an
 * interrupted build left. Until it is built a page reads the same values more slowly.
 */

declare(strict_types=1);

use App\Contracts\HasDeferredSteps;
use App\Support\Database\DeferredStep;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration implements HasDeferredSteps
{
    /**
     * Nothing at once: the index is the deferred step.
     */
    public function up(): void {}

    /**
     * Build the index without locking the table, first dropping an invalid one an interrupted build left.
     *
     * @return list<DeferredStep>
     */
    #[Override]
    public function deferredSteps(): array
    {
        return [
            DeferredStep::closure('Index the entry of each kept-apart value, for a page of the audit trail', static function (ConnectionInterface $connection): void {
                $left = $connection->selectOne(
                    "SELECT NOT pg_index.indisvalid AS invalid FROM pg_index JOIN pg_class ON pg_class.oid = pg_index.indexrelid
                    WHERE pg_class.relname = 'audit_sensitive_values_audit_entry_id_index' AND pg_class.relnamespace = current_schema()::regnamespace",
                );
                if (is_object($left) && ($left->invalid ?? false) === true) {
                    $connection->statement('DROP INDEX CONCURRENTLY audit_sensitive_values_audit_entry_id_index');
                }
                $connection->statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS audit_sensitive_values_audit_entry_id_index ON audit_sensitive_values (audit_entry_id)');
            }, '256MB'),
        ];
    }

    /**
     * Nothing to clean up.
     */
    #[Override]
    public function cleanup(): void {}
};
