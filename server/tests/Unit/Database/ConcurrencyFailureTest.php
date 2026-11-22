<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Support\Database\ConcurrencyFailure;
use App\Support\Database\TransactionTry;
use Illuminate\Database\DeadlockException;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\TestCase;

/**
 * Which failures the database stopped because others were changing the same records (docs/design.md API-28),
 * read from the driver's SQLSTATE anywhere in the chain, and when a try is run again after one.
 */
final class ConcurrencyFailureTest extends TestCase
{
    public function test_a_deadlock_and_a_serialization_failure_are_read_through_the_chain_and_nothing_else_is(): void
    {
        $deadlock = self::driverFailure('40P01');
        $wrapped = new DeadlockException('A nested transaction ended.', 0, new QueryException('pgsql', 'UPDATE things', [], $deadlock));

        $this->assertSame('40P01', ConcurrencyFailure::sqlStateOf($wrapped));
        $this->assertSame('40001', ConcurrencyFailure::sqlStateOf(self::driverFailure('40001')));
        $this->assertNull(ConcurrencyFailure::sqlStateOf(self::driverFailure('55P03')));
        $this->assertNull(ConcurrencyFailure::sqlStateOf(self::driverFailure('23505')));
        $this->assertNull(ConcurrencyFailure::sqlStateOf(new \RuntimeException('Not the database.')));
        $this->assertTrue(ConcurrencyFailure::isLockTimeout(new \RuntimeException('Wrapped.', 0, self::driverFailure('55P03'))));
        $this->assertFalse(ConcurrencyFailure::isLockTimeout($deadlock));
    }

    public function test_a_try_is_run_again_only_while_open_unmarked_and_not_the_last(): void
    {
        $tries = new TransactionTry;
        $deadlock = self::driverFailure('40P01');

        $this->assertFalse($tries->runsAgainAfter($deadlock), 'No try is open.');
        $tries->begin(1);
        $this->assertTrue($tries->runsAgainAfter($deadlock));
        $this->assertFalse($tries->runsAgainAfter(self::driverFailure('55P03')));
        $tries->markUnrepeatable();
        $this->assertFalse($tries->runsAgainAfter($deadlock), 'A marked try.');
        $tries->begin(2);
        $this->assertTrue($tries->runsAgainAfter($deadlock), 'A new try starts unmarked.');
        $tries->begin(TransactionTry::TRIES);
        $this->assertFalse($tries->runsAgainAfter($deadlock), 'The last try.');
        $tries->end();
        $this->assertSame(0, $tries->number());
    }

    /**
     * The driver's failure with a SQLSTATE, as PDO throws it.
     *
     * @param  string  $sqlState  The SQLSTATE.
     */
    private static function driverFailure(string $sqlState): \PDOException
    {
        $failure = new \PDOException("SQLSTATE[{$sqlState}]: a failure of the tests");
        $failure->errorInfo = [$sqlState, 7, 'a failure of the tests'];

        return $failure;
    }
}
