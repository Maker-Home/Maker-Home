<?php

/*
 * An index on the order the access record is listed in (docs/design.md ACC-13): newest first, by the
 * moment each check was answered for and then by its row. A page of the record is read through the index
 * and not by sorting every row, which grows with every scan. It is built in a deferred step, without
 * locking the table against new checks. Until it is built the same rows are read more slowly.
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
            DeferredStep::closure('Index the order of the access record', static function (ConnectionInterface $connection): void {
                $left = $connection->selectOne(
                    "SELECT NOT pg_index.indisvalid AS invalid FROM pg_index JOIN pg_class ON pg_class.oid = pg_index.indexrelid
                    WHERE pg_class.relname = 'access_records_checked_at_id_index' AND pg_class.relnamespace = current_schema()::regnamespace",
                );
                if (is_object($left) && ($left->invalid ?? false) === true) {
                    $connection->statement('DROP INDEX CONCURRENTLY access_records_checked_at_id_index');
                }
                $connection->statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS access_records_checked_at_id_index ON access_records (checked_at, id)');
            }, '256MB'),
        ];
    }

    /**
     * Nothing to clean up.
     */
    #[Override]
    public function cleanup(): void {}
};
