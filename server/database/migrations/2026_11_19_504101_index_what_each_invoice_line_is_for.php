<?php

/*
 * An index on the record each invoice line is for (docs/design.md PAY-16, SVC-2): a take of an item reads
 * whether a charge of an earlier take of the same item is not settled by the lines that name the item or
 * a holding of it, and reads them through the index and not by reading every line of the ledger. The
 * index on the line's type and record does not serve a lookup by the record alone. It is built in a
 * deferred step, without locking the table against new lines. Until it is built the same rows are read
 * more slowly.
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
            DeferredStep::closure('Index the record each invoice line is for', static function (ConnectionInterface $connection): void {
                $left = $connection->selectOne(
                    "SELECT NOT pg_index.indisvalid AS invalid FROM pg_index JOIN pg_class ON pg_class.oid = pg_index.indexrelid
                    WHERE pg_class.relname = 'invoice_lines_for_record_index' AND pg_class.relnamespace = current_schema()::regnamespace",
                );
                if (is_object($left) && ($left->invalid ?? false) === true) {
                    $connection->statement('DROP INDEX CONCURRENTLY invoice_lines_for_record_index');
                }
                $connection->statement('CREATE INDEX CONCURRENTLY IF NOT EXISTS invoice_lines_for_record_index ON invoice_lines (for_record)');
            }, '256MB'),
        ];
    }

    /**
     * Nothing to clean up.
     */
    #[Override]
    public function cleanup(): void {}
};
