<?php

declare(strict_types=1);

namespace Tests\Unit\Audit;

use App\Enums\StatementKind;
use App\Services\Audit\StatementClassifier;
use App\Support\Audit\WriteTarget;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * The write guard reads from a statement's text what it writes, and fails closed on what it cannot read.
 */
final class StatementClassifierTest extends TestCase
{
    /**
     * Texts and what they write, as `verb table` pairs.
     *
     * @return array<string, array{0: string, 1: StatementKind, 2: list<string>}>
     */
    public static function statements(): array
    {
        return [
            'a select' => ['select * from "people" where "id" = ?', StatementKind::Read, []],
            'a select for update' => ['select * from "people" where "id" = ? for update', StatementKind::Read, []],
            'a select for no key update' => ['SELECT * FROM people FOR NO KEY UPDATE SKIP LOCKED', StatementKind::Read, []],
            'a word inside a string' => ["select 'delete from people; update people set x = 1'", StatementKind::Read, []],
            'a word inside a comment' => ["select 1 -- delete from people\n", StatementKind::Read, []],
            'a word inside a block comment' => ['select /* update /* nested */ people */ 1', StatementKind::Read, []],
            'a quoted name that is a keyword' => ['select "update", "into" from "people"', StatementKind::Read, []],
            'the builder\'s insert' => ['insert into "people" ("name") values (?) returning "id"', StatementKind::Write, ['insert people']],
            'the builder\'s update' => ['update "people" set "name" = ? where "id" = ?', StatementKind::Write, ['update people']],
            'the builder\'s delete' => ['delete from "people" where "id" = ?', StatementKind::Write, ['delete people']],
            'a schema-qualified name' => ['UPDATE "public"."People" SET a = 1', StatementKind::Write, ['update People']],
            'an unquoted name folds' => ['UPDATE Public.People SET a = 1', StatementKind::Write, ['update people']],
            'delete from only' => ['DELETE FROM ONLY people', StatementKind::Write, ['delete people']],
            'an upsert' => ['insert into "jobs" ("a") values (?) on conflict ("a") do update set "a" = excluded."a"', StatementKind::Write, ['insert jobs']],
            'a write inside a with' => ['WITH gone AS (DELETE FROM people RETURNING id) SELECT * FROM gone', StatementKind::Write, ['delete people']],
            'insert from a select' => ['INSERT INTO cache SELECT * FROM people', StatementKind::Write, ['insert cache']],
            'update from another table' => ['UPDATE cache SET v = p.v FROM people p WHERE p.k = cache.k', StatementKind::Write, ['update cache']],
            'a merge' => ['MERGE INTO people p USING jobs j ON p.id = j.id WHEN MATCHED THEN UPDATE SET a = 1 WHEN NOT MATCHED THEN INSERT (a) VALUES (1)', StatementKind::Write, ['merge people']],
            'a truncate of two' => ['TRUNCATE TABLE ONLY people *, cache RESTART IDENTITY', StatementKind::Write, ['truncate people', 'truncate cache']],
            'a copy into a table' => ['COPY people (a, b) FROM STDIN', StatementKind::Write, ['insert people']],
            'a copy out of a table' => ['COPY people TO STDOUT', StatementKind::Read, []],
            'a copy of a query' => ['COPY (SELECT * FROM people) TO STDOUT', StatementKind::Read, []],
            'a select into' => ['SELECT * INTO TEMP copied FROM people', StatementKind::Write, ['insert copied']],
            'explain analyze runs it' => ['EXPLAIN ANALYZE DELETE FROM people', StatementKind::Write, ['delete people']],
            'explain with options in brackets' => ['EXPLAIN (ANALYZE, BUFFERS) UPDATE people SET a = 1', StatementKind::Write, ['update people']],
            'explain of a read' => ['EXPLAIN SELECT * FROM people', StatementKind::Read, []],
            'an explained table made' => ['EXPLAIN ANALYZE CREATE TABLE copy_of_people AS SELECT * FROM people', StatementKind::Schema, []],
            'an explained prepared statement run' => ['EXPLAIN ANALYZE EXECUTE gone', StatementKind::Opaque, []],
            'an explained cursor' => ['EXPLAIN DECLARE c CURSOR FOR SELECT 1', StatementKind::Opaque, []],
            'an explain of nothing' => ['EXPLAIN ANALYZE', StatementKind::Opaque, []],
            'a prepared write' => ['PREPARE wipe AS DELETE FROM people', StatementKind::Write, ['delete people']],
            'a second statement' => ['SELECT 1; DELETE FROM people', StatementKind::Write, ['delete people']],
            'a dollar-quoted string' => ['SELECT $x$ delete from people $x$', StatementKind::Read, []],
            'an escape string' => ["SELECT E'it\\'s; delete from people'", StatementKind::Read, []],
            'a transaction begun as text' => ['BEGIN', StatementKind::Opaque, []],
            'a savepoint made as text' => ['SAVEPOINT trans2', StatementKind::Opaque, []],
            'a savepoint released as text' => ['RELEASE SAVEPOINT trans2', StatementKind::Opaque, []],
            'a commit as text' => ['COMMIT', StatementKind::Opaque, []],
            'a commit after a write' => ['DELETE FROM jobs; COMMIT', StatementKind::Opaque, []],
            'a prepared transaction' => ["PREPARE TRANSACTION 'held'", StatementKind::Opaque, []],
            'a lock' => ['LOCK TABLE people IN SHARE MODE', StatementKind::Control, []],
            'a setting' => ["SET LOCAL lock_timeout = '1s'", StatementKind::Control, []],
            'a table made' => ['create table "people" ("id" bigserial primary key)', StatementKind::Schema, []],
            'a table dropped' => ['DROP TABLE people', StatementKind::Schema, []],
            'a table made from a read' => ['CREATE TABLE copied AS SELECT * FROM people', StatementKind::Schema, []],
            'a table made from a deleting query' => ['CREATE TABLE t AS WITH d AS (DELETE FROM people RETURNING *) SELECT * FROM d', StatementKind::Write, ['delete people']],
            'a temporary table made from an updating query' => ['CREATE TEMP TABLE t AS WITH d AS (UPDATE people SET a = 1 RETURNING *) SELECT * FROM d', StatementKind::Write, ['update people']],
            'a view made from a deleting query' => ['CREATE MATERIALIZED VIEW v AS WITH d AS (DELETE FROM people RETURNING *) SELECT * FROM d', StatementKind::Write, ['delete people']],
            'a foreign key with actions is no write' => ['create table "links" ("p" bigint references "people" on update cascade on delete cascade)', StatementKind::Schema, []],
            'a trigger is no write' => ['CREATE TRIGGER t BEFORE UPDATE ON people FOR EACH ROW EXECUTE FUNCTION f()', StatementKind::Schema, []],
            'a function body is no write' => ['CREATE FUNCTION f() RETURNS void AS $$ DELETE FROM people $$ LANGUAGE sql', StatementKind::Schema, []],
            'a column changed with an expression' => ["ALTER TABLE people ALTER COLUMN a TYPE text USING ''", StatementKind::Schema, []],
            'a truncate that cascades' => ['TRUNCATE jobs CASCADE', StatementKind::Opaque, []],
            'a truncate that restricts' => ['TRUNCATE jobs RESTRICT', StatementKind::Write, ['truncate jobs']],
            'a comment ended by a carriage return in a with' => ["WITH a AS (SELECT 1) --\rDELETE FROM people", StatementKind::Write, ['delete people']],
            'a comment ended by a carriage return' => ["--\rDELETE FROM people", StatementKind::Write, ['delete people']],
            'a second statement after a carriage return' => ["SELECT 1 --\r; DELETE FROM people", StatementKind::Write, ['delete people']],
            'a comment ended by a carriage return and a line feed' => ["SELECT 1 --\r\nDELETE FROM people", StatementKind::Write, ['delete people']],
            'a name in another schema' => ['DELETE FROM other.people', StatementKind::Opaque, []],
            'a name in the temporary schema' => ['INSERT INTO pg_temp.people VALUES (1)', StatementKind::Opaque, []],
            'a backslash before a quote in a plain string' => ["SELECT 'a\\' AS b, ' ; DELETE FROM people; --'", StatementKind::Opaque, []],
            'a backslash before a quote in a typed string' => ["SELECT text'a\\'' ; DELETE FROM people; --'", StatementKind::Opaque, []],
            'a backslash before a quote in a national string' => ["SELECT n'a\\'' ; DELETE FROM people; --'", StatementKind::Opaque, []],
            'a typed string' => ["SELECT text'a; delete from people'", StatementKind::Read, []],
            'a dollar-quote tag with a letter beyond ASCII' => ['SELECT $é$ delete from people $é$', StatementKind::Read, []],
            'an anonymous block' => ['DO $$ BEGIN DELETE FROM people; END $$', StatementKind::Opaque, []],
            'a procedure' => ['CALL tidy()', StatementKind::Opaque, []],
            'a prepared statement run' => ['EXECUTE wipe', StatementKind::Opaque, []],
            'an unknown first word' => ['VACUUMIZE people', StatementKind::Opaque, []],
            'an unterminated string' => ["UPDATE people SET a = 'open", StatementKind::Opaque, []],
            'a write with no table' => ['UPDATE (SELECT 1) SET a = 1', StatementKind::Opaque, []],
        ];
    }

    /**
     * @param  list<string>  $targets
     */
    #[DataProvider('statements')]
    public function test_a_statement_is_read_for_what_it_writes(string $sql, StatementKind $kind, array $targets): void
    {
        $found = (new StatementClassifier)->classify($sql);

        $this->assertSame($kind, $found->kind);
        $this->assertSame($targets, array_map(static fn (WriteTarget $target): string => $target->verb->value.' '.$target->table, $found->targets));
    }

    public function test_the_same_text_is_answered_from_what_was_kept_the_second_time(): void
    {
        $classifier = new StatementClassifier;
        $sql = 'delete from "people" where "id" = ?';

        $this->assertSame($classifier->classify($sql), $classifier->classify($sql));
    }

    public function test_past_the_limit_the_kept_answers_are_forgotten_and_read_again(): void
    {
        $classifier = new StatementClassifier(1);
        $first = $classifier->classify('delete from "people"');
        $classifier->classify('delete from "cards"');

        $again = $classifier->classify('delete from "people"');

        $this->assertNotSame($first, $again);
        $this->assertEquals($first, $again);
    }
}
