<?php

declare(strict_types=1);

namespace Tests\Unit\Database;

use App\Support\Database\DatabaseFailure;
use Illuminate\Database\QueryException;
use PHPUnit\Framework\TestCase;

/**
 * What a database failure keeps of the driver's error: its state and first line, never the detail that quotes
 * a value (LOG-3).
 */
final class DatabaseFailureTest extends TestCase
{
    public function test_a_failure_keeps_the_state_the_first_line_and_the_statement_and_never_the_detail(): void
    {
        $failure = $this->queryFailure('23505', "SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint \"people_email_unique\"\nDETAIL:  Key (email)=(someone@example.org) already exists.");

        $described = DatabaseFailure::describe($failure);

        $this->assertSame('SQLSTATE[23505]: Unique violation: 7 ERROR:  duplicate key value violates unique constraint "people_email_unique" (SQL: insert into "people" ("email") values (?))', $described);
        $this->assertStringNotContainsString('someone@example.org', $described);
        $this->assertStringNotContainsString('DETAIL', $described);
    }

    public function test_a_data_exception_keeps_only_its_state_since_its_first_line_quotes_the_value(): void
    {
        $failure = $this->queryFailure('22P02', 'SQLSTATE[22P02]: Invalid text representation: 7 ERROR:  invalid input syntax for type integer: "a value of a person"');

        $described = DatabaseFailure::describe($failure);

        $this->assertStringStartsWith('SQLSTATE[22P02]: a value was refused', $described);
        $this->assertStringNotContainsString('a value of a person', $described);
    }

    public function test_a_driver_failure_on_its_own_keeps_its_first_line_and_anything_else_its_message(): void
    {
        $driver = new \PDOException("SQLSTATE[23502]: Not null violation: 7 ERROR:  null value in column \"name\"\nDETAIL:  Failing row contains (1, private).");
        $driver->errorInfo = ['23502', 7, 'null value'];

        $this->assertSame('SQLSTATE[23502]: Not null violation: 7 ERROR:  null value in column "name"', DatabaseFailure::describe($driver));
        $this->assertSame('Something else failed.', DatabaseFailure::describe(new \RuntimeException('Something else failed.')));
    }

    /**
     * A failed statement as Laravel throws it, its bound values masked.
     *
     * @param  string  $state  The SQLSTATE.
     * @param  string  $message  The driver's message.
     */
    private function queryFailure(string $state, string $message): QueryException
    {
        $driver = new \PDOException($message);
        $driver->errorInfo = [$state, 7, $message];

        return new QueryException('pgsql', 'insert into "people" ("email") values (?)', ['someone@example.org'], $driver, [], null, true);
    }
}
