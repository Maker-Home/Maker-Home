<?php

declare(strict_types=1);

namespace Tests\Feature\IntegrationKeys;

use App\Contracts\HasDeferredSteps;
use App\Enums\RateLimits\SecurityEventType;
use App\Services\Audit\MigrationWindow;
use App\Services\IntegrationKeys\KeyUnusualUses;
use App\Services\RateLimits\SecurityEvents;
use App\Support\PublicIdGenerator;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The index on the key each security event is about (docs/design.md SEC-28, OPS-11): its deferred step,
 * which a test run's database is migrated without, is run here twice, as `mh db redefer` may run it, and
 * leaves one valid index on the key and the id; and a key's newest events can be read through it, so a key
 * counted from many addresses is read by its newest rows and not by all of them.
 */
final class KeyEventIndexTest extends TestCase
{
    private const string MIGRATION = '2026_11_13_120100_index_the_key_of_each_security_event.php';

    private const string INDEX = 'security_events_subject_key_index';

    /** How many addresses the flooded key is counted from, well past the most a key is read by. */
    private const int FLOOD = 300;

    /** How many other keys have an event each. */
    private const int OTHER_KEYS = 2700;

    public function test_the_step_run_twice_leaves_one_valid_index_and_a_keys_newest_events_are_read_through_it(): void
    {
        $steps = require database_path('migrations/'.self::MIGRATION);
        $this->assertInstanceOf(HasDeferredSteps::class, $steps);
        $window = $this->app->make(MigrationWindow::class);

        // As the runner of deferred steps runs a step: inside its migration's window.
        for ($run = 1; $run <= 2; $run++) {
            foreach ($steps->deferredSteps() as $step) {
                $window->during(static fn (): int => $step->perform(DB::connection()));
            }
        }

        $found = DB::select(
            'SELECT pg_index.indisvalid AS valid, pg_get_indexdef(pg_index.indexrelid) AS definition FROM pg_index JOIN pg_class ON pg_class.oid = pg_index.indexrelid
            WHERE pg_class.relname = ? AND pg_class.relnamespace = current_schema()::regnamespace',
            [self::INDEX],
        );
        $this->assertCount(1, $found);
        $this->assertTrue((bool) $found[0]->valid);
        $this->assertStringEndsWith("ON {$this->schema()}.security_events USING btree (split_part(subject, ' '::text, 1), id)", (string) $found[0]->definition, 'The index is on the key each event is about, then its id.');

        $ids = $this->app->make(PublicIdGenerator::class);
        $flooded = $ids->next()->value;
        $other = $ids->next()->value;
        $events = $this->app->make(SecurityEvents::class);
        for ($i = 0; $i < self::FLOOD; $i++) {
            $events->countRefusal(SecurityEventType::KeyNewAddress, $flooded.' 2001:db8:'.dechex($i).'::');
        }
        $events->countRefusal(SecurityEventType::KeyNewAddress, $other.' 192.0.2.9');
        // Events of other keys, so the two keys read are a small part of the table, as they are in use.
        for ($i = 0; $i < self::OTHER_KEYS; $i++) {
            $events->countRefusal(SecurityEventType::KeyNewAddress, $ids->next()->value.' 192.0.2.10');
        }
        $window->during(static fn (): bool => DB::statement('ANALYZE security_events'));
        $statements = [];
        DB::listen(static function (QueryExecuted $query) use (&$statements): void {
            $statements[] = [$query->sql, $query->bindings];
        });

        $read = $events->aboutKeys([SecurityEventType::KeyNewAddress, SecurityEventType::KeyUnusualVolume], [$flooded, $other], KeyUnusualUses::MOST);

        $this->assertCount(KeyUnusualUses::MOST + 1, $read);
        $this->assertNotSame([], $statements, 'A statement reads the events.');
        [$sql, $bindings] = $statements[0];
        // Which way the database takes is its own choice, by the table's statistics, which differ from one
        // run to the next: what is proved is that the statement can be read through the index. So it is
        // planned with every other index of the table taken away and the ways that read the whole table
        // switched off, inside a transaction that is rolled back, which leaves the index as the one way
        // to read it that is not switched off.
        $plan = $this->planWithTheIndexAlone($sql, $bindings, $window);
        $this->assertStringContainsString(self::INDEX, $plan, "The statement can read through the index:\n{$plan}");
        $this->assertStringContainsString('Limit', $plan, "Each key's read stops at its most:\n{$plan}");
    }

    /**
     * The plan of a statement over the security events with the index this test is about as the one way
     * to read the table that is not switched off: every other index of the table is dropped (an index
     * that holds a constraint by its constraint) and full and bitmap scans are switched off, inside a
     * transaction that is rolled back, so the table is left as it was.
     *
     * @param  string  $sql  The statement.
     * @param  array<int|string, mixed>  $bindings  Its bindings.
     * @param  MigrationWindow  $window  The window the dropping runs in, as a schema change.
     */
    private function planWithTheIndexAlone(string $sql, array $bindings, MigrationWindow $window): string
    {
        $others = DB::select(
            'SELECT index_class.relname AS name, pg_constraint.conname AS held_by FROM pg_index
            JOIN pg_class index_class ON index_class.oid = pg_index.indexrelid
            LEFT JOIN pg_constraint ON pg_constraint.conindid = pg_index.indexrelid AND pg_constraint.conrelid = pg_index.indrelid
            WHERE pg_index.indrelid = \'security_events\'::regclass AND index_class.relname <> ?',
            [self::INDEX],
        );
        $this->assertNotSame([], $others, 'The table has other indexes the statement could be read by.');
        DB::beginTransaction();
        try {
            return $window->during(static function () use ($others, $sql, $bindings): string {
                foreach ($others as $other) {
                    DB::statement($other->held_by === null ? 'DROP INDEX "'.$other->name.'"' : 'ALTER TABLE security_events DROP CONSTRAINT "'.$other->held_by.'"');
                }
                DB::statement('SET LOCAL enable_seqscan = off');
                DB::statement('SET LOCAL enable_bitmapscan = off');

                return implode("\n", array_map(static fn (\stdClass $line): string => (string) ($line->{'QUERY PLAN'} ?? ''), DB::select('EXPLAIN '.$sql, $bindings)));
            });
        } finally {
            DB::rollBack();
        }
    }

    /**
     * The schema the test's tables are in.
     */
    private function schema(): string
    {
        return (string) DB::scalar('SELECT current_schema()');
    }
}
