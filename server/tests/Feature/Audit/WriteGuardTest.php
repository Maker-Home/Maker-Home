<?php

declare(strict_types=1);

namespace Tests\Feature\Audit;

use App\Contracts\ActorContext;
use App\Enums\WorkingTable;
use App\Services\Audit\AuditedConnection;
use App\Services\Audit\MigrationWindow;
use App\Services\Audit\WorkingStore;
use App\Support\Audit\RecordWriteRefused;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Tests\Support\Audit\AuditedThing;
use Tests\Support\Audit\AuditTestTables;
use Tests\Support\Audit\Things;
use Tests\Support\FakeActorContext;
use Tests\TestCase;

/**
 * No statement reaches a record table around the audit path, whichever way it is sent, and the trail's
 * own tables are only ever added to (docs/design.md AUD-1, AUD-6, D154).
 */
final class WriteGuardTest extends TestCase
{
    private AuditedThing $thing;

    #[\Override]
    protected function setUp(): void
    {
        parent::setUp();
        AuditTestTables::ensure();
        $this->app->instance(ActorContext::class, new FakeActorContext(FakeActorContext::person()));
        $this->thing = DB::transaction(fn (): AuditedThing => Things::create(['name' => 'guarded-'.bin2hex(random_bytes(4))]));
    }

    public function test_every_connection_is_a_guarded_one(): void
    {
        $this->assertInstanceOf(AuditedConnection::class, DB::connection());
    }

    public function test_the_query_builder_cannot_insert_update_or_delete_a_record(): void
    {
        $attempts = [
            'insert' => fn (): bool => DB::table('audit_test_things')->insert(['public_id' => 'Sm4ggled00000000000001', 'name' => 'smuggled']),
            'update' => fn (): int => DB::table('audit_test_things')->where('id', $this->thing->id)->update(['name' => 'changed']),
            'delete' => fn (): int => DB::table('audit_test_things')->where('id', $this->thing->id)->delete(),
        ];
        foreach ($attempts as $verb => $attempt) {
            $this->assertRefused($attempt, $verb);
        }
        $this->assertUntouched();
    }

    public function test_a_raw_statement_cannot_write_a_record(): void
    {
        $id = $this->thing->id;
        $attempts = [
            'statement' => fn (): bool => DB::statement('UPDATE audit_test_things SET name = ? WHERE id = ?', ['changed', $id]),
            'update' => fn (): int => DB::update('update "public"."audit_test_things" set name = ? where id = ?', ['changed', $id]),
            'delete' => fn (): int => DB::delete('DELETE FROM ONLY audit_test_things WHERE id = ?', [$id]),
            'unprepared' => fn (): bool => DB::unprepared('SELECT 1; DELETE FROM audit_test_things'),
            'with' => fn (): array => DB::select('WITH gone AS (DELETE FROM audit_test_things WHERE id = ? RETURNING id) SELECT id FROM gone', [$id]),
            'truncate' => fn (): bool => DB::statement('TRUNCATE audit_test_things'),
            'do' => fn (): bool => DB::unprepared('DO $$ BEGIN DELETE FROM audit_test_things; END $$'),
        ];
        foreach ($attempts as $way => $attempt) {
            $this->assertRefused($attempt, $way);
        }
        $this->assertUntouched();
    }

    public function test_a_schema_statement_or_a_transaction_statement_cannot_reach_a_record(): void
    {
        $id = $this->thing->id;
        $attempts = [
            'a table made from a deleting query' => fn (): bool => DB::statement('CREATE TABLE guard_smuggled AS WITH gone AS (DELETE FROM audit_test_things WHERE id = ? RETURNING *) SELECT * FROM gone', [$id]),
            'a table made inside an explain' => fn (): bool => DB::statement('EXPLAIN ANALYZE CREATE TABLE guard_smuggled AS SELECT * FROM audit_test_things'),
            'a column rewritten' => fn (): bool => DB::statement("ALTER TABLE audit_test_things ALTER COLUMN name TYPE text USING 'changed'"),
            'a table dropped' => fn (): bool => DB::statement('DROP TABLE audit_test_links'),
            'a truncate that cascades from a framework table' => fn (): bool => DB::statement('TRUNCATE jobs CASCADE'),
            'a commit sent as text' => fn (): bool => DB::unprepared('COMMIT'),
            'a savepoint sent as text' => fn (): bool => DB::unprepared('SAVEPOINT smuggled'),
        ];
        foreach ($attempts as $way => $attempt) {
            $this->assertRefused(fn (): mixed => DB::transaction($attempt), $way);
        }
        $this->assertUntouched();
        $this->assertFalse(DB::getSchemaBuilder()->hasTable('guard_smuggled'));
    }

    public function test_a_mass_update_through_the_models_own_query_is_refused(): void
    {
        $attempts = [
            'mass update' => fn (): int => (new AuditedThing)->newQuery()->where('id', $this->thing->id)->update(['name' => 'changed']),
            'mass delete' => fn (): mixed => (new AuditedThing)->newQuery()->where('id', $this->thing->id)->delete(),
            'increment' => fn (): int|false => $this->thing->increment('id', 0),
            'insert' => fn (): bool => (new AuditedThing)->newQuery()->insert(['public_id' => 'Sm4ggled00000000000002', 'name' => 'smuggled']),
        ];
        foreach ($attempts as $way => $attempt) {
            $this->assertRefused(fn (): mixed => DB::transaction($attempt), $way);
        }
        $this->assertUntouched();
    }

    public function test_reads_pass_untouched(): void
    {
        $this->assertSame($this->thing->name, DB::table('audit_test_things')->where('id', $this->thing->id)->value('name'));
        $this->assertSame($this->thing->name, DB::selectOne('SELECT name FROM audit_test_things WHERE id = ? FOR UPDATE', [$this->thing->id])?->name);
    }

    public function test_the_trail_cannot_be_changed_by_the_application_or_by_the_database(): void
    {
        $this->assertRefused(fn (): int => DB::table('audit_entries')->where('record_public_id', $this->thing->public_id)->update(['action' => 'deleted']), 'update');
        $this->assertRefused(fn (): int => DB::table('audit_entries')->where('record_public_id', $this->thing->public_id)->delete(), 'delete');
        $this->assertRefused(fn (): bool => DB::table('audit_entries')->insert(['public_id' => 'F0rged0000000000000001']), 'insert');
        $this->assertRefused(fn (): int => DB::table('audit_sensitive_values')->where('record_public_id', $this->thing->public_id)->delete(), 'kept-apart delete');

        // Even past the application's guard, on the connection's own handle, the database refuses.
        $pdo = DB::connection()->getPdo();
        foreach (['UPDATE audit_entries SET action = \'deleted\'', 'DELETE FROM audit_entries', 'TRUNCATE audit_entries CASCADE', 'TRUNCATE audit_sensitive_values', 'UPDATE audit_sensitive_values SET field = \'x\''] as $statement) {
            try {
                $pdo->exec($statement);
                $this->fail("The database let through: {$statement}");
            } catch (\PDOException $refusal) {
                $this->assertStringContainsString('only ever added to', $refusal->getMessage());
            }
        }
        $this->assertSame(1, DB::table('audit_entries')->where('record_public_id', $this->thing->public_id)->count());
    }

    public function test_a_working_table_this_system_writes_is_written_through_the_store_and_no_other_way(): void
    {
        $this->assertRefused(fn (): int => DB::table('migration_steps')->where('migration', 'none-such')->delete(), 'delete');

        $store = $this->app->make(WorkingStore::class);
        $this->assertSame(0, $store->write(WorkingTable::MigrationSteps, fn (Builder $table): int => $table->where('migration', 'none-such')->delete()));
        $this->assertSame(0, $store->statement(WorkingTable::MigrationSteps, 'DELETE FROM migration_steps WHERE migration = ?', ['none-such']));
        $this->assertRefused(
            fn (): mixed => $store->write(WorkingTable::MigrationSteps, fn (Builder $table): int => DB::table('audit_test_things')->where('id', $this->thing->id)->delete()),
            'record write inside the store',
        );
        $this->assertUntouched();
    }

    public function test_a_table_the_framework_writes_is_left_to_it(): void
    {
        $this->assertSame(0, DB::table('cache')->where('key', 'none-such')->delete());
    }

    public function test_a_deferred_step_writes_records_inside_the_migration_window_and_only_there(): void
    {
        $window = $this->app->make(MigrationWindow::class);
        $id = $this->thing->id;

        $changed = $window->during(fn (): int => DB::update('UPDATE audit_test_things SET name = name WHERE id = ?', [$id]));

        $this->assertSame(1, $changed);
        $this->assertFalse($window->isOpen());
        $this->assertRefused(fn (): int => DB::update('UPDATE audit_test_things SET name = name WHERE id = ?', [$id]), 'after the step');
    }

    /**
     * Assert that some work's statement was stopped by the guard.
     *
     * @param  \Closure(): mixed  $attempt  The work.
     * @param  string  $way  What is being tried, for the failure message.
     */
    private function assertRefused(\Closure $attempt, string $way): void
    {
        try {
            $attempt();
            $this->fail("The guard let through: {$way}");
        } catch (RecordWriteRefused $refusal) {
            $this->assertNotSame('', $refusal->getMessage());
        }
    }

    /**
     * Assert that the test's record is as it was made.
     */
    private function assertUntouched(): void
    {
        $this->assertSame($this->thing->name, DB::table('audit_test_things')->where('id', $this->thing->id)->value('name'));
        $this->assertSame(0, DB::table('audit_test_things')->where('name', 'smuggled')->count());
    }
}
