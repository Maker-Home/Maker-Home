<?php

declare(strict_types=1);

namespace Tests\Feature\Ledger;

use App\Contracts\NamedLock;
use App\Models\People\Person;
use App\Services\Audit\CurrentActorContext;
use App\Services\Ledger\Ledger;
use Illuminate\Support\Facades\DB;
use Tests\Support\FakeActorContext;
use Tests\Support\Ledger\LedgerLockOrderWatch;

/**
 * The watch of the ledger's one order of locks ({@see LedgerLockOrderWatch}) follows savepoints as the
 * database does. First what the database does, on this database, with the locks taken as the ledger takes
 * them: a payer's ledger lock and row taken in a savepoint that is rolled back are free to a second
 * connection at once, and taken in one that is released they are not. Then the watch: what a rollback to a
 * savepoint lets go it forgets, and only that; what a released savepoint took it keeps and still orders
 * against later locks; savepoints nest by depth; and a rollback of the whole transaction forgets all.
 * The watch counts a transaction as the system's when it is opened beneath the system's code, so each
 * transaction here is opened beneath the system's actor context, as the system's work is done.
 */
final class LedgerLockOrderWatchTest extends LedgerTestCase
{
    public function test_a_payers_ledger_lock_and_row_taken_in_a_savepoint_rolled_back_are_free_to_another_connection(): void
    {
        $payer = $this->people->person();
        DB::beginTransaction();
        try {
            DB::beginTransaction();
            $this->lockAsTheLedgerDoes($payer);
            $this->assertSame([false, false], $this->anotherConnectionGets($payer), 'While the savepoint stands, both are held.');
            DB::rollBack();

            $this->assertSame([true, true], $this->anotherConnectionGets($payer), 'The rollback to the savepoint let both go.');
        } finally {
            DB::rollBack(0);
        }
    }

    public function test_a_payers_ledger_lock_and_row_taken_in_a_savepoint_released_stay_held(): void
    {
        $payer = $this->people->person();
        DB::beginTransaction();
        try {
            // Savepoints by hand go to the driver: the system's connection runs no transaction control as a statement.
            DB::getPdo()->exec('SAVEPOINT watch_check');
            $this->lockAsTheLedgerDoes($payer);
            DB::getPdo()->exec('RELEASE SAVEPOINT watch_check');

            $this->assertSame([false, false], $this->anotherConnectionGets($payer), 'A released savepoint keeps both in the transaction.');
        } finally {
            DB::rollBack(0);
        }
    }

    public function test_a_row_taken_in_a_savepoint_rolled_back_is_forgotten(): void
    {
        [$one, $other] = [$this->people->person(), $this->people->person()];

        $faults = $this->watched(function () use ($one, $other): void {
            DB::transaction(function () use ($one, $other): void {
                DB::beginTransaction();
                $this->row($one);
                DB::rollBack();
                $this->ledgerLock($other);
            });
        });

        $this->assertSame([], $faults, 'The row was let go before the ledger lock was asked.');
    }

    public function test_a_row_taken_in_a_savepoint_released_is_kept_and_ordered_against_a_later_ledger_lock(): void
    {
        [$one, $other] = [$this->people->person(), $this->people->person()];

        $faults = $this->watched(function () use ($one, $other): void {
            DB::transaction(function () use ($one, $other): void {
                DB::transaction(fn (): Person => $this->row($one));
                $this->ledgerLock($other);
            });
        });

        $this->assertCount(1, $faults, 'The row is still held when the ledger lock is asked.');
    }

    public function test_a_row_taken_before_a_savepoint_is_kept_through_its_rollback(): void
    {
        [$one, $other] = [$this->people->person(), $this->people->person()];

        $faults = $this->watched(function () use ($one, $other): void {
            DB::transaction(function () use ($one, $other): void {
                $this->row($one);
                DB::beginTransaction();
                DB::rollBack();
                $this->ledgerLock($other);
            });
        });

        $this->assertCount(1, $faults, 'The rollback lets go only what was taken after the savepoint.');
    }

    public function test_savepoints_nest_by_depth(): void
    {
        [$one, $other] = [$this->people->person(), $this->people->person()];

        $innerRolledBack = $this->watched(function () use ($one, $other): void {
            DB::transaction(function () use ($one, $other): void {
                DB::transaction(function () use ($one): void {
                    DB::beginTransaction();
                    $this->row($one);
                    DB::rollBack();
                });
                $this->ledgerLock($other);
            });
        });
        $outerRolledBack = $this->watched(function () use ($one, $other): void {
            DB::transaction(function () use ($one, $other): void {
                DB::beginTransaction();
                DB::transaction(fn (): Person => $this->row($one));
                DB::rollBack();
                $this->ledgerLock($other);
            });
        });
        $innerOnlyRolledBack = $this->watched(function () use ($one, $other): void {
            DB::transaction(function () use ($one, $other): void {
                DB::transaction(function () use ($one): void {
                    $this->row($one);
                    DB::beginTransaction();
                    DB::rollBack();
                });
                $this->ledgerLock($other);
            });
        });

        $this->assertSame([], $innerRolledBack, 'A row of the inner savepoint, rolled back, is let go.');
        $this->assertSame([], $outerRolledBack, 'A row of an inner savepoint released into an outer one rolled back is let go with it.');
        $this->assertCount(1, $innerOnlyRolledBack, 'A row of the outer savepoint stays through the rollback of an inner one.');
    }

    public function test_a_rollback_of_the_whole_transaction_forgets_everything(): void
    {
        [$one, $other] = [$this->people->person(), $this->people->person()];

        $faults = $this->watched(function () use ($one, $other): void {
            try {
                DB::transaction(function () use ($one): void {
                    $this->row($one);

                    throw new \RuntimeException('Undone.');
                });
            } catch (\RuntimeException) {
            }
            DB::transaction(fn (): bool => $this->ledgerLock($other));
        });

        $this->assertSame([], $faults);
    }

    /**
     * The faults the watch finds in some work, done as the system's.
     *
     * @param  \Closure(): void  $work  The work.
     * @return list<string>
     */
    private function watched(\Closure $work): array
    {
        $this->assertNotNull($this->lockOrder);
        // The system's own actor context, whichever one the test base binds: the work runs beneath it.
        $actors = $this->app->make(CurrentActorContext::class);

        return $this->lockOrder->faultsOf(static function () use ($actors, $work): void {
            $actors->actingAs(FakeActorContext::person(), $work);
        });
    }

    /**
     * Take a payer's ledger lock and read the payer under a lock of their row, as the ledger does.
     *
     * @param  Person  $payer  The payer.
     */
    private function lockAsTheLedgerDoes(Person $payer): void
    {
        $this->assertTrue($this->ledgerLock($payer));
        $this->row($payer);
    }

    /**
     * Take a payer's ledger lock for the transaction, by the lock and the name the ledger uses.
     *
     * @param  Person  $payer  The payer.
     */
    private function ledgerLock(Person $payer): bool
    {
        return $this->app->make(NamedLock::class)->acquireForTransaction(Ledger::payerLock($payer->id), 1.0);
    }

    /**
     * Read a person under a shared lock of their row, as the ledger reads a payer.
     *
     * @param  Person  $person  The person.
     */
    private function row(Person $person): Person
    {
        $this->assertNotNull(DB::table('people')->where('id', $person->id)->lock('for share')->first());

        return $person;
    }

    /**
     * Whether a second connection gets the payer's ledger lock and their row at once, without waiting.
     *
     * @param  Person  $payer  The payer.
     * @return array{0: bool, 1: bool} The ledger lock, then the row.
     */
    private function anotherConnectionGets(Person $payer): array
    {
        $other = new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
        $other->beginTransaction();
        try {
            $lock = $other->prepare('select pg_try_advisory_xact_lock(hashtextextended(?, 0))');
            $lock->execute([Ledger::payerLock($payer->id)]);
            $row = $other->prepare('select id from people where id = ? for no key update skip locked');
            $row->execute([$payer->id]);

            return [in_array($lock->fetchColumn(), [true, 't', 1, '1'], true), $row->fetchColumn() !== false];
        } finally {
            $other->rollBack();
        }
    }
}
