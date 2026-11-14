<?php

/*
 * An index on the first part of each security event's subject (docs/design.md SEC-28), which for the
 * events about an integration key is the key's public id: a key's page, the list of keys and the report
 * read each key's newest events by that part, and the queue reads a key's counts by it, through the index
 * and not by reading every row. It is built in a deferred step, without locking the table against new
 * counts. Until it is built the same rows are read more slowly.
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
            DeferredStep::closure('Index the key each security event is about', static function (ConnectionInterface $connection): void {
                $left = $connection->selectOne(
                    "SELECT NOT pg_index.indisvalid AS invalid FROM pg_index JOIN pg_class ON pg_class.oid = pg_index.indexrelid
                    WHERE pg_class.relname = 'security_events_subject_key_index' AND pg_class.relnamespace = current_schema()::regnamespace",
                );
                if (is_object($left) && ($left->invalid ?? false) === true) {
                    $connection->statement('DROP INDEX CONCURRENTLY security_events_subject_key_index');
                }
                $connection->statement("CREATE INDEX CONCURRENTLY IF NOT EXISTS security_events_subject_key_index ON security_events (split_part(subject, ' ', 1), id)");
            }, '256MB'),
        ];
    }

    /**
     * Nothing to clean up.
     */
    #[Override]
    public function cleanup(): void {}
};
