<?php

declare(strict_types=1);

namespace Tests\Feature\Database;

use App\Contracts\NamedLock;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The named lock on the run's own database, against a second connection standing in for another
 * process.
 */
final class PostgresNamedLockTest extends TestCase
{
    public function test_the_transaction_form_is_held_until_the_transaction_ends(): void
    {
        $locks = $this->app->make(NamedLock::class);
        $other = $this->otherConnection();

        DB::transaction(function () use ($locks, $other): void {
            $this->assertTrue($locks->acquireForTransaction('lockTest.transaction', 0));
            $this->assertTrue($locks->isHeld('lockTest.transaction'));
            $this->assertFalse($this->tryLock($other, 'lockTest.transaction'));
        });

        $this->assertFalse($locks->isHeld('lockTest.transaction'));
        $this->assertTrue($this->tryLock($other, 'lockTest.transaction'));
    }

    public function test_the_transaction_form_is_refused_outside_a_transaction(): void
    {
        $this->expectException(\LogicException::class);
        $this->app->make(NamedLock::class)->acquireForTransaction('lockTest.noTransaction', 0);
    }

    public function test_a_wait_that_runs_out_answers_no_and_leaves_the_transaction_usable(): void
    {
        $locks = $this->app->make(NamedLock::class);
        $other = $this->otherConnection();
        $this->assertTrue($this->tryLock($other, 'lockTest.waited'));

        DB::transaction(function () use ($locks): void {
            $this->assertFalse($locks->acquireForTransaction('lockTest.waited', 0.05));
            $this->assertSame(1, (int) DB::scalar('SELECT 1'));
            $this->assertSame('0', DB::scalar("SELECT current_setting('lock_timeout')"));
        });
        $this->assertFalse($locks->acquireForSession('lockTest.waited', 0.05));

        $other->exec('SELECT pg_advisory_unlock_all()');
        DB::transaction(function () use ($locks): void {
            $this->assertTrue($locks->acquireForTransaction('lockTest.waited', 0.05));
        });
    }

    public function test_the_session_form_is_counted_and_held_until_released(): void
    {
        $locks = $this->app->make(NamedLock::class);
        $other = $this->otherConnection();

        $this->assertTrue($locks->acquireForSession('lockTest.session', 0));
        $this->assertTrue($locks->acquireForSession('lockTest.session', 1));
        $this->assertTrue($locks->releaseForSession('lockTest.session'));
        $this->assertFalse($this->tryLock($other, 'lockTest.session'), 'Taken twice, it is still held after one release.');
        $this->assertTrue($locks->releaseForSession('lockTest.session'));
        $this->assertFalse($locks->isHeld('lockTest.session'));
        $this->assertTrue($this->tryLock($other, 'lockTest.session'));
        $this->assertFalse($locks->releaseForSession('lockTest.notHeld'));
    }

    /**
     * Try a session lock on the other connection.
     *
     * @param  \PDO  $connection  The other connection.
     * @param  string  $name  The lock's name.
     */
    private function tryLock(\PDO $connection, string $name): bool
    {
        $statement = $connection->prepare('SELECT pg_try_advisory_lock(hashtextextended(?, 0))::int');
        $statement->execute([$name]);

        return (int) $statement->fetchColumn() === 1;
    }

    /**
     * A second connection to the run's database.
     */
    private function otherConnection(): \PDO
    {
        return new \PDO(
            'pgsql:host='.getenv('MH_DB_HOSTNAME').';port='.getenv('MH_DB_PORT').';dbname='.DB::connection()->getDatabaseName(),
            (string) getenv('MH_DB_USERNAME'),
            (string) getenv('MH_DB_PASSWORD'),
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION],
        );
    }
}
