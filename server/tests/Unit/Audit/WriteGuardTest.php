<?php

declare(strict_types=1);

namespace Tests\Unit\Audit;

use App\Enums\WorkingTable;
use App\Enums\WriteVerb;
use App\Services\Audit\MigrationWindow;
use App\Services\Audit\StatementClassifier;
use App\Services\Audit\WriteGuard;
use App\Support\Audit\RecordWriteRefused;
use PHPUnit\Framework\TestCase;

/**
 * What the write guard lets through, decided from a statement's text with no database.
 */
final class WriteGuardTest extends TestCase
{
    private MigrationWindow $window;

    private WriteGuard $guard;

    #[\Override]
    protected function setUp(): void
    {
        $this->window = new MigrationWindow;
        $this->guard = new WriteGuard(new StatementClassifier, $this->window);
    }

    public function test_reads_and_session_settings_pass(): void
    {
        $this->guard->check('select * from "people"');
        $this->guard->check("SET LOCAL lock_timeout = '1s'");
        $this->guard->check('SHOW search_path');
        $this->addToAssertionCount(3);
    }

    public function test_a_schema_statement_passes_only_in_a_migration(): void
    {
        $statements = ['CREATE TABLE people (id bigint)', "ALTER TABLE people ALTER COLUMN a TYPE text USING ''", 'DROP TABLE audit_entries', 'CREATE DATABASE other'];

        $this->assertSame($statements, $this->refused($statements));
        $this->window->during(function () use ($statements): void {
            foreach ($statements as $sql) {
                $this->guard->check($sql);
            }
        });
        $this->addToAssertionCount(1);
    }

    public function test_transaction_statements_sent_as_text_are_refused(): void
    {
        $statements = ['BEGIN', 'SAVEPOINT trans2', 'RELEASE SAVEPOINT trans2', 'ROLLBACK TO SAVEPOINT trans2', 'COMMIT'];

        $this->assertSame($statements, $this->refused($statements));
    }

    public function test_a_table_made_from_a_writing_query_is_refused_as_the_write_it_is(): void
    {
        $this->expectException(RecordWriteRefused::class);
        $this->expectExceptionMessage('people');
        $this->guard->check('CREATE TABLE t AS WITH d AS (DELETE FROM people RETURNING *) SELECT * FROM d');
    }

    public function test_a_truncate_that_cascades_is_refused_even_of_a_framework_table(): void
    {
        $this->guard->check('TRUNCATE jobs');
        $this->addToAssertionCount(1);

        $this->expectException(RecordWriteRefused::class);
        $this->guard->check('TRUNCATE jobs CASCADE');
    }

    public function test_a_record_write_is_refused_without_an_opening(): void
    {
        $this->expectException(RecordWriteRefused::class);
        $this->expectExceptionMessage('people');
        $this->guard->check('update "people" set "name" = ? where "id" = ?');
    }

    public function test_an_opening_lets_through_one_statement_of_its_table_and_verb(): void
    {
        $refusals = $this->guard->forRecordWrite('people', WriteVerb::Update, function (): array {
            $refusals = [];
            foreach (['delete from "people"', 'update "cards" set "a" = 1', 'update "people" set "a" = 1', 'update "people" set "a" = 2'] as $sql) {
                try {
                    $this->guard->check($sql);
                } catch (RecordWriteRefused) {
                    $refusals[] = $sql;
                }
            }

            return $refusals;
        });

        $this->assertSame(['delete from "people"', 'update "cards" set "a" = 1', 'update "people" set "a" = 2'], $refusals);
        $this->expectException(RecordWriteRefused::class);
        $this->guard->check('update "people" set "a" = 1');
    }

    public function test_an_opening_does_not_cover_a_statement_that_writes_a_second_table(): void
    {
        $this->expectException(RecordWriteRefused::class);
        $this->guard->forRecordWrite('people', WriteVerb::Delete, function (): void {
            $this->guard->check('WITH a AS (DELETE FROM people) DELETE FROM cards');
        });
    }

    public function test_a_framework_table_passes_and_a_store_table_needs_the_store(): void
    {
        $this->guard->check('delete from "cache" where "key" = ?');
        $this->guard->forWorkingTable(WorkingTable::IdempotencyKeys, function (): void {
            $this->guard->check('delete from "idempotency_keys"');
        });
        $this->addToAssertionCount(2);

        $this->expectException(RecordWriteRefused::class);
        $this->guard->check('delete from "idempotency_keys"');
    }

    public function test_the_trail_only_inserts_and_removes_kept_apart_values(): void
    {
        $this->guard->asAuditTrail(function (): void {
            $this->guard->check('insert into "audit_entries" ("a") values (?)');
            $this->guard->check('delete from "audit_sensitive_values" where "id" in (?)');
        });
        $refused = 0;
        $this->assertSame(['delete from "audit_sensitive_values" where "id" in (?)'], $this->refused(['delete from "audit_sensitive_values" where "id" in (?)']));
        foreach (['update "audit_entries" set "a" = 1', 'delete from "audit_entries"', 'truncate audit_entries'] as $sql) {
            try {
                $this->guard->asAuditTrail(function () use ($sql): void {
                    $this->guard->check($sql);
                });
            } catch (RecordWriteRefused) {
                $refused++;
            }
        }
        $this->assertSame(3, $refused);

        $this->expectException(RecordWriteRefused::class);
        $this->guard->check('insert into "audit_entries" ("a") values (?)');
    }

    public function test_a_migration_may_write_anything_and_nothing_else_may_write_blind(): void
    {
        $this->window->during(function (): void {
            $this->guard->check('DO $$ BEGIN DELETE FROM people; END $$');
        });
        $this->window->open();
        $this->guard->check('update "people" set "a" = 1');
        $this->window->close();
        $this->addToAssertionCount(2);

        $this->expectException(RecordWriteRefused::class);
        $this->guard->check('CALL tidy()');
    }

    /**
     * The statements among some that the guard refuses, in order.
     *
     * @param  list<string>  $statements  The statements.
     * @return list<string>
     */
    private function refused(array $statements): array
    {
        $refused = [];
        foreach ($statements as $sql) {
            try {
                $this->guard->check($sql);
            } catch (RecordWriteRefused) {
                $refused[] = $sql;
            }
        }

        return $refused;
    }
}
