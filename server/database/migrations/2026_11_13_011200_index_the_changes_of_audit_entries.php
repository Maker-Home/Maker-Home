<?php

/*
 * An index on what each audit entry changed (docs/design.md AUD-7), so a person's history finds the
 * records that name them, and the records that name those, through the index and not by reading every
 * entry. It holds each field's values, so it answers "which entries hold this value as a field's before
 * or after" (jsonb_path_ops, containment only). It is built in a deferred step, without locking the
 * table against new entries: on a trail of real size it takes minutes. Until it is built the history
 * reads the same entries more slowly.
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
            DeferredStep::closure('Index what each audit entry changed, for a person\'s history', static function (ConnectionInterface $connection): void {
                $left = $connection->selectOne(
                    "SELECT NOT pg_index.indisvalid AS invalid FROM pg_index JOIN pg_class ON pg_class.oid = pg_index.indexrelid
                    WHERE pg_class.relname = 'audit_entries_changes_index' AND pg_class.relnamespace = current_schema()::regnamespace",
                );
                if (is_object($left) && ($left->invalid ?? false) === true) {
                    $connection->statement('DROP INDEX CONCURRENTLY audit_entries_changes_index');
                }
                $connection->statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS audit_entries_changes_index ON audit_entries USING gin (changes jsonb_path_ops)');
            }, '512MB'),
        ];
    }

    /**
     * Nothing to clean up.
     */
    #[Override]
    public function cleanup(): void {}
};
